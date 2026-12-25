<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Database;

use OmniPHP\Config;
use OmniPHP\Database\AsyncPostgresPdo;
use OmniPHP\Database\AsyncPostgresStatement;
use OmniPHP\Database\Blueprint;
use OmniPHP\Database\DatabaseManager;
use OmniPHP\Database\DB;
use OmniPHP\Database\MigrationRunner;
use OmniPHP\Database\Schema;
use OmniPHP\Database\UpsertValue;
use Owner888\Async\AbortController;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class AsyncPostgresTest extends TestCase
{
    private ?AsyncPostgresPdo $pdo = null;

    protected function setUp(): void
    {
        Loop::reset();
        DB::disconnect();
        DatabaseManager::closeAll();
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            try {
                $this->pdo->exec('DROP SCHEMA IF EXISTS omniphp_pg_test CASCADE');
            } catch (\Throwable) {
                // ignore
            }
            $this->pdo->close();
            $this->pdo = null;
        }
        DB::disconnect();
        DatabaseManager::closeAll();
    }

    // ==================== Pure Parameter Tokenizer Unit Tests ====================

    public function testTranslateParametersPreservesLiteralsCommentsCastsAndJsonbOperators(): void
    {
        // 1. Positional ? with string literals, escaped quotes, E-strings, dollar quotes, comments, casts, JSONB operators
        $sql = <<<'SQL'
            SELECT 'what?' AS q1,
                   'it''s ?' AS q2,
                   E'escaped \' ?' AS q3,
                   $$dollar ? quote$$ AS q4,
                   $tag$nested ? tag$tag$ AS q5,
                   "col?name",
                   data ?? 'email' AS has_email,
                   data ?| array['a','b'] AS has_any,
                   data ?& array['a','b'] AS has_all,
                   val::int AS casted -- comment with ?
            /* outer /* nested ? comment */ ? */
            FROM users
            WHERE id = ? AND status = ? AND note = ?
        SQL;

        [$pgSql, $params] = AsyncPostgresStatement::translateParameters($sql, [10, 'active', 'hi?']);

        self::assertSame([10, 'active', 'hi?'], $params);
        self::assertStringContainsString("'what?'", $pgSql);
        self::assertStringContainsString("'it''s ?'", $pgSql);
        self::assertStringContainsString("E'escaped \\' ?'", $pgSql);
        self::assertStringContainsString('$$dollar ? quote$$', $pgSql);
        self::assertStringContainsString('$tag$nested ? tag$tag$', $pgSql);
        self::assertStringContainsString('"col?name"', $pgSql);
        self::assertStringContainsString("data ? 'email'", $pgSql);
        self::assertStringContainsString("data ?| array['a','b']", $pgSql);
        self::assertStringContainsString("data ?& array['a','b']", $pgSql);
        self::assertStringContainsString('val::int', $pgSql);
        self::assertStringContainsString('WHERE id = $1 AND status = $2 AND note = $3', $pgSql);

        // 2. Named parameters with reuse & ::cast coexistence
        $namedSql = 'SELECT :uid::varchar AS u1, :uid AS u2 WHERE status = :status';
        [$pgNamed, $namedParams] = AsyncPostgresStatement::translateParameters($namedSql, [
            ':uid' => 'abcdef0123456789',
            'status' => 1,
        ]);
        self::assertSame('SELECT $1::varchar AS u1, $1 AS u2 WHERE status = $2', $pgNamed);
        self::assertSame(['abcdef0123456789', 1], $namedParams);
    }

    // ==================== Live PostgreSQL 18 Integration Tests ====================

    /** @return array<string, mixed> */
    private function pgConfig(array $overrides = []): array
    {
        if (!extension_loaded('pgsql')) {
            self::markTestSkipped('ext-pgsql not loaded');
        }
        $host = getenv('PG_TEST_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('PG_TEST_PORT') ?: 5432);
        $db = getenv('PG_TEST_DATABASE') ?: 'omniphp_test';
        $user = getenv('PG_TEST_USER') ?: (function_exists('get_current_user') ? get_current_user() : 'postgres');
        $pass = getenv('PG_TEST_PASSWORD') ?: '';

        $sock = @fsockopen($host, $port, $errno, $errstr, 0.5);
        if (!$sock) {
            self::markTestSkipped("Local PostgreSQL not reachable on {$host}:{$port} ({$errstr})");
        }
        fclose($sock);

        return array_merge([
            'driver' => 'pgsql',
            'host' => $host,
            'port' => $port,
            'database' => $db,
            'username' => $user,
            'password' => $pass,
            'schema' => 'omniphp_pg_test, public',
            'pool_size' => 8,
            'connect_timeout' => 3.0,
            'query_timeout' => 5.0,
        ], $overrides);
    }

    private function bootPg(array $overrides = []): AsyncPostgresPdo
    {
        $cfg = $this->pgConfig($overrides);
        $pdo = new AsyncPostgresPdo($cfg);
        $pdo->exec('DROP SCHEMA IF EXISTS omniphp_pg_test CASCADE; CREATE SCHEMA omniphp_pg_test; SET search_path TO omniphp_pg_test, public');
        $pdo->close();

        $this->pdo = new AsyncPostgresPdo($cfg);
        DB::init($this->pdo, $cfg);
        return $this->pdo;
    }

    public function testDriverAttributesTypesJsonbAndBinaryRoundtrip(): void
    {
        $pdo = $this->bootPg();

        self::assertSame('pgsql', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        self::assertSame('async ext-pgsql', $pdo->getAttribute(PDO::ATTR_SERVER_INFO));
        self::assertNotSame('', (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION));

        // Verify DatabaseManager::connection('pgsql') works too
        Config::set('database.pg_secondary', $this->pgConfig());
        $sec = DatabaseManager::connection('pg_secondary');
        self::assertInstanceOf(AsyncPostgresPdo::class, $sec);
        self::assertSame('pgsql', $sec->getAttribute(PDO::ATTR_DRIVER_NAME));
        DatabaseManager::closeConnection('pg_secondary');

        // Native types: bool, null, int, float, bytea, jsonb + JSONB ? operator
        $pdo->exec('CREATE TABLE type_check (
            id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
            flag BOOLEAN NOT NULL,
            score DOUBLE PRECISION,
            note TEXT,
            meta JSONB NOT NULL,
            blob BYTEA
        )');

        $binary = "\x00\x01\x02\xfe\xffhello-bytea";
        $stmt = $pdo->prepare('INSERT INTO type_check (flag, score, note, meta, blob) VALUES (?, ?, ?, ?::jsonb, ?) RETURNING id');
        $stmt->bindValue(1, true, PDO::PARAM_BOOL);
        $stmt->bindValue(2, 98.5);
        $stmt->bindValue(3, null, PDO::PARAM_NULL);
        $stmt->bindValue(4, json_encode(['email' => 'a@b.test', 'q' => 'what?']));
        $stmt->bindValue(5, $binary, PDO::PARAM_LOB);
        $stmt->execute();

        $id = (int) $stmt->fetchColumn();
        self::assertSame(1, $id);
        self::assertSame('1', $pdo->lastInsertId());

        // Query using JSONB `?` (escaped via `??`) alongside positional `?`
        $q = $pdo->prepare("SELECT * FROM type_check WHERE meta ?? 'email' AND id = ? AND flag = ?");
        $q->execute([$id, true]);
        $row = $q->fetch(PDO::FETCH_ASSOC);

        self::assertIsArray($row);
        self::assertSame(1, $row['id']);
        self::assertTrue($row['flag']);
        self::assertSame(98.5, $row['score']);
        self::assertNull($row['note']);
        self::assertSame($binary, $row['blob']);
        self::assertSame('what?', json_decode((string) $row['meta'], true)['q']);
    }

    public function testPreparedFirstReturnsNullWithoutWarningsOnEmptyResults(): void
    {
        $pdo = $this->bootPg(['pool_size' => 1]);
        $pdo->exec('CREATE TABLE first_lookup (id INTEGER PRIMARY KEY, available BOOLEAN NOT NULL)');
        $pdo->exec('INSERT INTO first_lookup VALUES (1, TRUE)');

        // Reuse the same prepared statement on the Fiber fast path, including after a miss.
        Async::run(static function (): void {
            $lookup = static fn (int $id): ?array => DB::table('first_lookup')->where('id', $id)->first();
            $expected = ['id' => 1, 'available' => true];
            self::assertSame($expected, $lookup(1));
            self::assertNull($lookup(2));
            self::assertNull($lookup(3));
            self::assertSame($expected, $lookup(1));
        });
    }

    public function testQueryBuilderDialectUpsertLocksSoftDeletesAndMultiSchema(): void
    {
        $this->bootPg();

        Schema::create('omniphp_pg_test.articles', static function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('title', 120);
            $table->integer('views')->default(0);
            $table->boolean('published')->default(0);
            $table->json('tags')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        self::assertTrue(Schema::hasTable('omniphp_pg_test.articles'));
        self::assertTrue(Schema::hasColumn('omniphp_pg_test.articles', 'slug'));
        self::assertTrue(Schema::hasIndex('omniphp_pg_test.articles', 'uniq_slug'));

        // insertGetId (uses atomic RETURNING "id")
        $id1 = (int) DB::table('omniphp_pg_test.articles')->insertGetId([
            'slug' => 'pg-18',
            'title' => 'PostgreSQL 18 Fiber',
            'views' => 10,
            'published' => true,
            'tags' => json_encode(['pg', 'fiber']),
        ]);
        $id2 = (int) DB::table('omniphp_pg_test.articles')->insertGetId([
            'slug' => 'strict-types',
            'title' => 'Strict Types',
            'views' => 5,
            'published' => false,
        ]);
        self::assertSame(1, $id1);
        self::assertSame(2, $id2);

        // Verify updated_at BEFORE UPDATE trigger advances updated_at automatically
        $before = DB::table('omniphp_pg_test.articles')->where('id', $id1)->first();
        usleep(15_000);
        DB::table('omniphp_pg_test.articles')->where('id', $id1)->update(['title' => 'PostgreSQL 18 Async']);
        $after = DB::table('omniphp_pg_test.articles')->where('id', $id1)->first();
        self::assertNotSame($before['updated_at'], $after['updated_at']);

        // insertOrIgnore skips conflicting unique keys cleanly via ON CONFLICT DO NOTHING
        $inserted = DB::table('omniphp_pg_test.articles')->insertOrIgnore([
            ['slug' => 'pg-18', 'title' => 'Duplicate Ignored', 'views' => 999],
            ['slug' => 'ignored-new', 'title' => 'Fresh Row', 'views' => 1],
        ], 'slug');
        self::assertSame(1, $inserted);
        self::assertSame('PostgreSQL 18 Async', DB::table('omniphp_pg_test.articles')->where('slug', 'pg-18')->value('title'));
        DB::table('omniphp_pg_test.articles')->where('slug', 'ignored-new')->delete();

        // Raw PDO INSERT (without RETURNING) populates lastInsertId() via session-scoped lastval()
        $pdo = DB::connection();
        $rawStmt = $pdo->prepare('INSERT INTO omniphp_pg_test.articles (slug, title, views) VALUES (?, ?, ?)');
        $rawStmt->execute(['raw-pdo-1', 'Raw PDO Insert', 3]);
        $rawId1 = (int) $pdo->lastInsertId();
        self::assertGreaterThan(2, $rawId1);

        $pdo->beginTransaction();
        $rawStmt->execute(['raw-pdo-2', 'Raw PDO Insert In Tx', 4]);
        $rawId2 = (int) $pdo->lastInsertId();
        self::assertSame($rawId1 + 1, $rawId2);
        $pdo->rollBack();
        DB::table('omniphp_pg_test.articles')->where('slug', 'raw-pdo-1')->delete();

        // Upsert (ON CONFLICT DO UPDATE with UpsertValue::increment & overwrite)
        DB::table('omniphp_pg_test.articles')->upsert(
            [
                ['slug' => 'pg-18', 'title' => 'PG 18 Updated', 'views' => 10, 'published' => true],
                ['slug' => 'new-post', 'title' => 'Brand New', 'views' => 1, 'published' => true],
            ],
            'slug',
            ['title', 'views' => UpsertValue::increment(5)],
        );
        $upserted = DB::table('omniphp_pg_test.articles')->where('slug', 'pg-18')->first();
        self::assertSame('PG 18 Updated', $upserted['title']);
        self::assertSame(15, $upserted['views']);
        self::assertSame(3, DB::table('omniphp_pg_test.articles')->count());

        // Laravel-ported QueryBuilder methods: whereJsonContains, whereColumn, selectRaw(bindings), havingRaw, decrement($extra)
        $jsonMatches = DB::table('omniphp_pg_test.articles')
            ->whereNotNull('tags')
            ->whereJsonContains('tags', 'fiber')
            ->get();
        self::assertCount(1, $jsonMatches);
        self::assertSame('pg-18', $jsonMatches[0]['slug']);

        $colMatches = DB::table('omniphp_pg_test.articles')
            ->whereColumn('updated_at', '>=', 'created_at')
            ->count();
        self::assertSame(3, $colMatches);

        $havingRows = DB::table('omniphp_pg_test.articles')
            ->selectRaw('published, SUM(CASE WHEN views >= ? THEN 1 ELSE 0 END) AS high_views', [10])
            ->groupBy('published')
            ->havingRaw('SUM(CASE WHEN views >= ? THEN 1 ELSE 0 END) > 0', [10])
            ->get();
        self::assertCount(1, $havingRows);
        self::assertSame(1, (int) $havingRows[0]['high_views']);

        DB::table('omniphp_pg_test.articles')
            ->where('slug', 'pg-18')
            ->decrement('views', 3, ['title' => 'PG 18 Decremented']);
        $afterDec = DB::table('omniphp_pg_test.articles')->where('slug', 'pg-18')->first();
        self::assertSame(12, $afterDec['views']);
        self::assertSame('PG 18 Decremented', $afterDec['title']);

        // Laravel DB facade & QueryBuilder alignment: select/selectOne/scalar/statement/transactionLevel/doesntExist/whereIn(subquery)/insert(multi)/Schema::hasColumns
        self::assertSame(1, (int) DB::scalar('SELECT 1 AS ok'));
        self::assertSame('pg-18', DB::selectOne('SELECT slug FROM omniphp_pg_test.articles WHERE slug = ?', ['pg-18'])['slug'] ?? null);
        self::assertSame(0, DB::transactionLevel());
        self::assertTrue(Schema::hasColumns('omniphp_pg_test.articles', ['slug', 'title', 'created_at', 'updated_at', 'deleted_at']));
        self::assertTrue(DB::table('omniphp_pg_test.articles')->where('slug', 'no-such-slug')->doesntExist());

        $subMatches = DB::table('omniphp_pg_test.articles')
            ->whereIn('id', DB::table('omniphp_pg_test.articles')->select('id')->where('slug', 'pg-18'))
            ->latest('id')
            ->skip(0)
            ->take(1)
            ->get();
        self::assertCount(1, $subMatches);
        self::assertSame('pg-18', $subMatches[0]['slug']);

        DB::table('omniphp_pg_test.articles')->insert([
            ['slug' => 'batch-1', 'title' => 'Batch 1', 'views' => 1],
            ['slug' => 'batch-2', 'title' => 'Batch 2', 'views' => 2],
        ]);
        self::assertSame(2, DB::table('omniphp_pg_test.articles')->whereIn('slug', ['batch-1', 'batch-2'])->count());
        DB::table('omniphp_pg_test.articles')->whereIn('slug', ['batch-1', 'batch-2'])->delete();

        // Pagination (Laravel: paginate($perPage, $columns, $pageName, $page)), inRandomOrder (RANDOM()), and row locks (FOR UPDATE / FOR SHARE) inside transaction
        $page = DB::table('omniphp_pg_test.articles')->orderBy('id', 'asc')->paginate(2, ['id', 'slug'], 'page', 1);
        self::assertCount(2, $page['data']);
        self::assertSame(3, $page['total']);
        self::assertSame(2, $page['per_page']);
        self::assertSame(1, $page['current_page']);
        self::assertSame(2, $page['last_page']);
        self::assertArrayHasKey('slug', $page['data'][0]);
        self::assertArrayNotHasKey('title', $page['data'][0]);

        // Laravel find($id, $columns) & get($columns) & whereBetween($col, [$min, $max]) & delete($id)
        $foundCols = DB::table('omniphp_pg_test.articles')->find($id1, ['id', 'slug']);
        self::assertSame(['id', 'slug'], array_keys($foundCols));
        $betweenRows = DB::table('omniphp_pg_test.articles')->whereBetween('views', [1, 1000])->get(['id', 'slug']);
        self::assertNotEmpty($betweenRows);
        $tmpId = (int) DB::table('omniphp_pg_test.articles')->insertGetId([
            'slug' => 'tmp-delete-by-id',
            'title' => 'Tmp',
            'views' => 0,
            'published' => false,
        ]);
        self::assertSame(1, DB::table('omniphp_pg_test.articles')->delete($tmpId));

        $random = DB::table('omniphp_pg_test.articles')->inRandomOrder()->limit(2)->get();
        self::assertCount(2, $random);

        DB::transaction(static function () use ($id1): void {
            $locked = DB::table('omniphp_pg_test.articles')->where('id', $id1)->lockForUpdate()->first();
            self::assertSame($id1, $locked['id']);
            $shared = DB::table('omniphp_pg_test.articles')->where('id', $id1)->sharedLock()->first();
            self::assertSame($id1, $shared['id']);

            // Nested DB::transaction() via SAVEPOINT: commit inner + rollback failed inner without aborting outer
            $nestedVal = DB::transaction(static fn () => (int) DB::scalar('SELECT 123'));
            self::assertSame(123, $nestedVal);
            try {
                DB::transaction(static function (): void {
                    DB::table('omniphp_pg_test.articles')->insert([
                        'slug' => 'rolled-back-nested',
                        'title' => 'Should rollback',
                        'views' => 0,
                        'published' => false,
                    ]);
                    throw new \RuntimeException('abort inner savepoint');
                });
            } catch (\RuntimeException) {
                // Expected inner rollback
            }
            self::assertTrue(DB::table('omniphp_pg_test.articles')->where('slug', 'rolled-back-nested')->doesntExist());
        });

        // Soft delete + truncate RESTART IDENTITY
        DB::table('omniphp_pg_test.articles')->where('id', $id2)->update(['deleted_at' => date('Y-m-d H:i:sP')]);
        self::assertSame(2, DB::table('omniphp_pg_test.articles')->whereNull('deleted_at')->count());

        DB::table('omniphp_pg_test.articles')->truncate();
        $resetId = (int) DB::table('omniphp_pg_test.articles')->insertGetId([
            'slug' => 'after-truncate',
            'title' => 'Sequence Reset',
            'views' => 0,
            'published' => true,
        ]);
        self::assertSame(1, $resetId);

        // Schema alter: addColumn, renameColumn, dropColumn, createIndex, dropIndex, hasConstraint
        Schema::table('omniphp_pg_test.articles', static function (Blueprint $table): void {
            $table->string('author', 64)->nullable();
            $table->index('author', 'idx_articles_author');
        });
        self::assertTrue(Schema::hasColumn('omniphp_pg_test.articles', 'author'));
        self::assertTrue(Schema::hasIndex('omniphp_pg_test.articles', 'idx_articles_author'));
        self::assertTrue(Schema::hasConstraint('omniphp_pg_test.articles', 'articles_pkey'));

        Schema::renameColumn('omniphp_pg_test.articles', 'author', 'writer');
        self::assertFalse(Schema::hasColumn('omniphp_pg_test.articles', 'author'));
        self::assertTrue(Schema::hasColumn('omniphp_pg_test.articles', 'writer'));

        Schema::dropIndex('omniphp_pg_test.articles', 'idx_articles_author');
        self::assertFalse(Schema::hasIndex('omniphp_pg_test.articles', 'idx_articles_author'));

        Schema::dropColumn('omniphp_pg_test.articles', 'writer');
        self::assertFalse(Schema::hasColumn('omniphp_pg_test.articles', 'writer'));
    }

    public function testTransactionalDdlMigrationRollbackAndIdempotency(): void
    {
        $this->bootPg();
        $tmpDir = sys_get_temp_dir() . '/omniphp_pg_mig_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0755, true);

        try {
            // Migration 1: valid table creation
            file_put_contents($tmpDir . '/2026_12_08_000001_create_widgets.php', ltrim(<<<'PHP'
                <?php
                declare(strict_types=1);
                use OmniPHP\Database\Blueprint;
                use OmniPHP\Database\Migration;
                use OmniPHP\Database\Schema;
                return new class extends Migration {
                    public function up(): void {
                        Schema::create('widgets', function (Blueprint $table): void {
                            $table->id();
                            $table->string('code', 32)->unique();
                            $table->timestamps();
                            $table->softDeletes();
                        });
                    }
                    public function down(): void {
                        Schema::dropIfExists('widgets');
                    }
                };
            PHP));

            // Migration 2: creates a table then fails -> PG transactional DDL MUST roll back table creation!
            file_put_contents($tmpDir . '/2026_12_08_000002_failing_ddl.php', ltrim(<<<'PHP'
                <?php
                declare(strict_types=1);
                use OmniPHP\Database\Blueprint;
                use OmniPHP\Database\Migration;
                use OmniPHP\Database\Schema;
                return new class extends Migration {
                    public function up(): void {
                        Schema::create('should_rollback_tbl', function (Blueprint $table): void {
                            $table->id();
                        });
                        throw new \RuntimeException('Simulated failure mid-migration');
                    }
                    public function down(): void {
                        Schema::dropIfExists('should_rollback_tbl');
                    }
                };
            PHP));

            $runner = new MigrationRunner($tmpDir);
            try {
                $runner->migrate();
                self::fail('Expected failing migration to throw');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('Simulated failure', $e->getMessage());
            }

            // Migration 1 committed, Migration 2's CREATE TABLE was atomically rolled back!
            self::assertTrue(Schema::hasTable('widgets'));
            self::assertFalse(Schema::hasTable('should_rollback_tbl'));

            // Remove failing migration & re-run -> idempotent (0 pending)
            unlink($tmpDir . '/2026_12_08_000002_failing_ddl.php');
            self::assertSame([], $runner->migrate());
        } finally {
            array_map('unlink', glob($tmpDir . '/*.php') ?: []);
            @rmdir($tmpDir);
        }
    }

    public function testConcurrentFibersNonBlockingTransactionsPoolBackpressureTimeoutAndRecovery(): void
    {
        $pdo = $this->bootPg(['pool_size' => 3, 'query_timeout' => 5.0]);
        $pdo->exec('CREATE TABLE tx_items (id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, label TEXT NOT NULL)');

        // 1. Non-blocking proof: 3 concurrent pg_sleep(0.15) + concurrent timer Fiber finish in < 0.30s
        Async::run(static function () use ($pdo): void {
            $timerTicks = 0;
            $t0 = microtime(true);

            $fTimer = Async::spawn(static function () use (&$timerTicks): void {
                for ($i = 0; $i < 4; $i++) {
                    Async::delay(0.03);
                    $timerTicks++;
                }
            });

            $queries = [];
            for ($i = 1; $i <= 3; $i++) {
                $queries[] = Async::spawn(static fn (): mixed => $pdo->query("SELECT pg_sleep(0.15), {$i} AS n")->fetchColumn(1));
            }

            $results = array_map(static fn ($f) => $f->await(), $queries);
            $fTimer->await();
            $elapsed = microtime(true) - $t0;

            self::assertSame([1, 2, 3], $results);
            self::assertSame(4, $timerTicks);
            self::assertLessThan(0.35, $elapsed, "3 concurrent 150ms PG queries should overlap, took {$elapsed}s");
        });

        // 2. Concurrent Fiber transaction isolation: Fiber A inserts & rolls back, Fiber B inserts & commits
        Async::run(static function () use ($pdo): void {
            $fa = Async::spawn(static function () use ($pdo): void {
                $pdo->beginTransaction();
                self::assertTrue($pdo->inTransaction());
                $pdo->prepare('INSERT INTO tx_items (label) VALUES (?)')->execute(['rolled_back']);
                Async::delay(0.08);
                $pdo->rollBack();
                self::assertFalse($pdo->inTransaction());
            });

            $fb = Async::spawn(static function () use ($pdo): void {
                Async::delay(0.02);
                $pdo->beginTransaction();
                self::assertTrue($pdo->inTransaction());
                $pdo->prepare('INSERT INTO tx_items (label) VALUES (?)')->execute(['committed']);
                Async::delay(0.02);
                $pdo->commit();
                self::assertFalse($pdo->inTransaction());
            });

            $fa->await();
            $fb->await();
        });

        $labels = $pdo->query('SELECT label FROM tx_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['committed'], $labels);

        // 3. Pool backpressure: pool_size=3 with 7 concurrent queries queues cleanly via Deferred waiters
        Async::run(static function () use ($pdo): void {
            $fibers = [];
            for ($i = 1; $i <= 7; $i++) {
                $fibers[] = Async::spawn(static fn (): mixed => $pdo->query("SELECT pg_sleep(0.03), {$i} AS k")->fetchColumn(1));
            }
            $vals = array_map(static fn ($f) => $f->await(), $fibers);
            self::assertSame([1, 2, 3, 4, 5, 6, 7], $vals);
            self::assertLessThanOrEqual(3, $pdo->pool()->activeCount());
        });

        // 4. Query timeout + pg_cancel_query + clean recovery
        $timedOut = false;
        $t0 = microtime(true);
        try {
            $pdo->runQuery('SELECT pg_sleep(3.0)', [], [], 0.12);
        } catch (PDOException $e) {
            $timedOut = true;
            self::assertSame('57014', $e->errorInfo[0] ?? null);
        }
        self::assertTrue($timedOut, 'Expected long PG query to time out with SQLSTATE 57014');
        self::assertLessThan(0.8, microtime(true) - $t0);

        // 5. AbortSignal cancellation
        $aborted = false;
        Async::run(static function () use ($pdo, &$aborted): void {
            $ac = new AbortController();
            Async::spawn(static function () use ($ac): void {
                Async::delay(0.08);
                $ac->abort();
            });
            try {
                $pdo->runQuery('SELECT pg_sleep(3.0)', [], [], 5.0, $ac->signal);
            } catch (PDOException $e) {
                $aborted = true;
                self::assertSame('57014', $e->errorInfo[0] ?? null);
            }
        });
        self::assertTrue($aborted, 'Expected query to cancel via AbortSignal');

        // 6. Error inside TX -> rollback -> pool stays completely healthy
        try {
            $pdo->beginTransaction();
            $pdo->exec('SELECT * FROM nonexistent_table_xyz');
            self::fail('Expected syntax/undefined table PDOException');
        } catch (PDOException $e) {
            self::assertSame('42P01', $e->errorInfo[0] ?? null);
            $pdo->rollBack();
        }
        self::assertSame(1, $pdo->query('SELECT 1 AS ok')->fetchColumn());
    }

    public function testLongPostgresQueryDoesNotBlockConcurrentHttpRequests(): void
    {
        $pdo = $this->bootPg(['pool_size' => 4, 'query_timeout' => 5.0]);

        Async::run(static function () use ($pdo): void {
            $server = new \Owner888\Server\Http\HttpServer(
                static function (\Owner888\Server\Http\Request $req, \Owner888\Server\Http\ResponseWriter $writer) use ($pdo): void {
                    if ($req->path === '/slow-pg') {
                        $val = $pdo->query('SELECT pg_sleep(0.20), 99 AS ans')->fetchColumn(1);
                        $writer->text('slow:' . $val);
                        return;
                    }
                    $writer->text('fast:ok');
                },
                new \Owner888\Server\ServerConfig(host: '127.0.0.1', port: 0, drainTimeout: 1.0),
            );
            $server->listen();
            $port = $server->port();
            $serverFiber = Async::spawn(static fn () => $server->serve());

            try {
                $http = new \Owner888\Http\HttpClient();
                $slowFiber = Async::spawn(static fn () => $http->send(new \Owner888\Http\Request('GET', "http://127.0.0.1:{$port}/slow-pg", ['Connection' => 'close']))->body->all());

                // Give /slow-pg 20ms to enter pg_sleep(0.20) on PostgreSQL
                Async::delay(0.02);
                $fastStart = microtime(true);
                $fastBody = $http->send(new \Owner888\Http\Request('GET', "http://127.0.0.1:{$port}/fast", ['Connection' => 'close']))->body->all();
                $fastElapsed = microtime(true) - $fastStart;

                $slowBody = $slowFiber->await();

                self::assertSame('fast:ok', $fastBody);
                self::assertSame('slow:99', $slowBody);
                self::assertLessThan(0.10, $fastElapsed, "Fast HTTP request was blocked by slow PG query ({$fastElapsed}s)");
            } finally {
                $server->stop();
                $serverFiber->await();
            }
        });
    }

    public function testFiberKernelCleansAbandonedTransactionAndInsertIdOnReusedFiber(): void
    {
        $pdo = $this->bootPg(['pool_size' => 4, 'query_timeout' => 5.0]);
        $pdo->exec('CREATE TABLE fiber_cleanup_items (id SERIAL PRIMARY KEY, label TEXT NOT NULL)');

        \OmniPHP\Http\Router::clear();
        \OmniPHP\Http\RequestLogger::disable();

        \OmniPHP\Http\Router::get('/abandon', static function (\OmniPHP\Http\Context $ctx): void {
            DB::beginTransaction();
            DB::insert('INSERT INTO fiber_cleanup_items (label) VALUES (?)', ['abandoned']);
            $ctx->json([
                'in_tx' => DB::inTransaction(),
                'last_id' => DB::lastInsertId(),
                'fiber' => spl_object_id(\Fiber::getCurrent()),
            ]);
            // Intentionally return without commit/rollBack
        });

        \OmniPHP\Http\Router::get('/check', static function (\OmniPHP\Http\Context $ctx): void {
            $ctx->json([
                'in_tx' => DB::inTransaction(),
                'last_id' => DB::lastInsertId(),
                'fiber' => spl_object_id(\Fiber::getCurrent()),
            ]);
        });

        try {
            Async::run(static function () use ($pdo): void {
                $server = new \Owner888\Server\Http\HttpServer(
                    \OmniPHP\Http\FiberKernel::handle(...),
                    new \Owner888\Server\ServerConfig(
                        host: '127.0.0.1',
                        port: 0,
                        drainTimeout: 1.0,
                        http2: true,
                        streamFiberPoolSize: 4,
                    ),
                );
                $server->listen();
                $port = $server->port();
                $serverFiber = Async::spawn(static fn () => $server->serve());

                try {
                    // Sibling Fiber holds its own active transaction concurrently
                    $siblingStarted = new \Owner888\Async\Deferred();
                    $allowCommit = new \Owner888\Async\Deferred();
                    $sibling = Async::spawn(static function () use ($pdo, $siblingStarted, $allowCommit): bool {
                        DB::beginTransaction();
                        DB::insert('INSERT INTO fiber_cleanup_items (label) VALUES (?)', ['sibling-committed']);
                        $siblingStarted->complete(null);
                        $allowCommit->future->await();
                        $stillInTx = DB::inTransaction();
                        DB::commit();
                        return $stillInTx;
                    });
                    $siblingStarted->future->await();

                    // 1. Two sequential HTTP/1.1 Keep-Alive requests reuse one handler Fiber
                    $sock = \Owner888\Async\Socket::connect('127.0.0.1', $port);
                    try {
                        $sock->write("GET /abandon HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: keep-alive\r\n\r\n");
                        $r1 = self::readSimpleHttpJson($sock);
                        self::assertTrue($r1['in_tx']);
                        self::assertNotSame('0', $r1['last_id']);

                        $sock->write("GET /check HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                        $r2 = self::readSimpleHttpJson($sock);
                        self::assertSame($r1['fiber'], $r2['fiber'], 'Keep-Alive requests must reuse the same Fiber');
                        self::assertFalse($r2['in_tx'], 'Abandoned transaction must not leak to next request on reused Fiber');
                        self::assertSame('0', $r2['last_id'], 'lastInsertId must not leak to next request on reused Fiber');
                    } finally {
                        $sock->close();
                    }

                    // 2. Two sequential HTTP/2 streams on the same connection reuse a pooled handler Fiber
                    $h2 = \Owner888\Async\Socket::connect('127.0.0.1', $port);
                    try {
                        $enc = new \Owner888\Http\Http2\HpackEncoder();
                        $h2->write(
                            \Owner888\Server\Http\Http2\Frame::PREFACE
                            . \Owner888\Server\Http\Http2\Frame::encode(\Owner888\Server\Http\Http2\Frame::SETTINGS, 0, 0)
                            . \Owner888\Server\Http\Http2\Frame::encode(
                                \Owner888\Server\Http\Http2\Frame::HEADERS,
                                \Owner888\Server\Http\Http2\Frame::END_HEADERS | \Owner888\Server\Http\Http2\Frame::END_STREAM,
                                1,
                                $enc->encode([[':method', 'GET'], [':scheme', 'http'], [':authority', '127.0.0.1'], [':path', '/abandon']]),
                            ),
                        );
                        $h2r1 = self::readH2JsonResponse($h2, 1);
                        self::assertTrue($h2r1['in_tx']);
                        self::assertNotSame('0', $h2r1['last_id']);

                        $h2->write(\Owner888\Server\Http\Http2\Frame::encode(
                            \Owner888\Server\Http\Http2\Frame::HEADERS,
                            \Owner888\Server\Http\Http2\Frame::END_HEADERS | \Owner888\Server\Http\Http2\Frame::END_STREAM,
                            3,
                            $enc->encode([[':method', 'GET'], [':scheme', 'http'], [':authority', '127.0.0.1'], [':path', '/check']]),
                        ));
                        $h2r2 = self::readH2JsonResponse($h2, 3);
                        self::assertSame($h2r1['fiber'], $h2r2['fiber'], 'HTTP/2 pooled stream must reuse the same Fiber');
                        self::assertFalse($h2r2['in_tx'], 'Abandoned HTTP/2 transaction must not leak to reused Fiber');
                        self::assertSame('0', $h2r2['last_id'], 'Abandoned HTTP/2 lastInsertId must not leak to reused Fiber');
                    } finally {
                        $h2->close();
                    }

                    $allowCommit->complete(null);
                    self::assertTrue($sibling->await(), 'Clearing another Fiber must not affect sibling transaction');
                    // Sibling's clean connection stays idle; abandoned dirty connections were evicted (0 checked out)
                    self::assertSame(1, $pdo->pool()->activeCount());
                    self::assertSame(1, $pdo->pool()->idleCount());
                } finally {
                    $server->stop();
                    $serverFiber->await();
                }
            });

            $labels = $pdo->query('SELECT label FROM fiber_cleanup_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
            self::assertSame(['sibling-committed'], $labels);
        } finally {
            \OmniPHP\Http\Router::clear();
            \OmniPHP\Http\RequestLogger::enable();
        }
    }

    /** @return array<string, mixed> */
    private static function readSimpleHttpJson(\Owner888\Async\Socket $sock): array
    {
        $buf = '';
        while (!str_contains($buf, "\r\n\r\n")) {
            $chunk = $sock->read(4096, 3.0);
            if ($chunk === null || $chunk === '') {
                break;
            }
            $buf .= $chunk;
        }
        [$head, $body] = explode("\r\n\r\n", $buf, 2);
        if (preg_match('/Content-Length:\s*(\d+)/i', $head, $m)) {
            $len = (int) $m[1];
            while (strlen($body) < $len) {
                $more = $sock->read(4096, 3.0);
                if ($more === null || $more === '') {
                    break;
                }
                $body .= $more;
            }
        }
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        return $decoded;
    }

    /** @return array<string, mixed> */
    private static function readH2JsonResponse(\Owner888\Async\Socket $sock, int $streamId): array
    {
        $body = '';
        $readExact = static function (int $n) use ($sock): string {
            $buf = '';
            while (strlen($buf) < $n) {
                $chunk = $sock->read($n - strlen($buf), 3.0);
                if ($chunk === null || $chunk === '') {
                    throw new \RuntimeException('Unexpected EOF on HTTP/2 test socket');
                }
                $buf .= $chunk;
            }
            return $buf;
        };
        while (true) {
            $head = $readExact(9);
            $len = (ord($head[0]) << 16) | (ord($head[1]) << 8) | ord($head[2]);
            $type = ord($head[3]);
            $flags = ord($head[4]);
            $id = unpack('N', $head, 5)[1] & 0x7fffffff;
            $payload = $len > 0 ? $readExact($len) : '';
            if ($type === \Owner888\Server\Http\Http2\Frame::SETTINGS && ($flags & \Owner888\Server\Http\Http2\Frame::ACK) === 0) {
                $sock->write(\Owner888\Server\Http\Http2\Frame::encode(\Owner888\Server\Http\Http2\Frame::SETTINGS, \Owner888\Server\Http\Http2\Frame::ACK, 0));
            } elseif ($id === $streamId && $type === \Owner888\Server\Http\Http2\Frame::DATA) {
                $body .= $payload;
                if (($flags & \Owner888\Server\Http\Http2\Frame::END_STREAM) !== 0) {
                    /** @var array<string, mixed> $decoded */
                    $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                    return $decoded;
                }
            }
        }
    }
}
