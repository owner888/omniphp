<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Database;

use OmniPHP\Database\DB;
use OmniPHP\Database\QueryBuilder;
use OmniPHP\Logger;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * 只测 SQL 拼接与 bindings，不落库：用内存 SQLite 提供 driver 名（标识符转义用双引号）
 */
final class QueryBuilderTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
    }

    private function table(string $name = 'users'): QueryBuilder
    {
        return new QueryBuilder($this->pdo, $name);
    }

    public function testPlainSelect(): void
    {
        $this->assertSame('SELECT * FROM "users"', $this->table()->toSql());
    }

    public function testSelectSubAcceptsBuildersExplicitClosuresAndBoundExpressions(): void
    {
        $sub = (new \OmniPHP\Query\QueryBuilder($this->pdo, 'orders'))->select('id')->where('id', 7);
        $factory = new class ($sub) {
            public function __construct(private \OmniPHP\Query\QueryBuilder $query) {}
            public function query(): \OmniPHP\Query\QueryBuilder
            {
                return $this->query;
            }
        };
        foreach ([$sub, fn () => $sub, $factory->query(...)] as $projection) {
            $query = $this->table()->selectSub($projection, 'order_id')->where('active', 1);
            $this->assertSame('SELECT *, (SELECT "id" FROM "orders" WHERE "id" = ?) AS "order_id" FROM "users" WHERE "active" = ?', $query->toSql());
            $this->assertSame([7, 1], $query->getBindings());
        }
        $q = $this->table()->where('active', 1)->selectSub(DB::raw('SELECT ?', ["a' ?"]), 'flag');
        $this->assertSame('SELECT *, (SELECT ?) AS "flag" FROM "users" WHERE "active" = ?', $q->toSql());
        $this->assertSame(["a' ?", 1], $q->getBindings());
        $this->pdo->exec('CREATE TABLE users (active INTEGER)');
        $this->pdo->exec('INSERT INTO users VALUES (1), (0)');
        $this->assertSame(["a' ?"], $q->statement()->fetchAll(PDO::FETCH_COLUMN, 1));
    }

    public function testWhereChainProducesPlaceholdersAndBindings(): void
    {
        $q = $this->table()->where('status', 1)->where('age', '>', 18)->orWhere('vip', true);

        $this->assertSame(
            'SELECT * FROM "users" WHERE "status" = ? AND "age" > ? OR "vip" = ?',
            $q->toSql()
        );
        $this->assertSame([1, 18, true], $q->getBindings());
    }

    public function testWhereInNullAndBetween(): void
    {
        $q = $this->table()
            ->whereIn('id', [1, 2, 3])
            ->whereNull('deleted_at')
            ->whereBetween('score', [10, 20]);

        $this->assertSame(
            'SELECT * FROM "users" WHERE "id" IN (?, ?, ?) AND "deleted_at" IS NULL AND "score" BETWEEN ? AND ?',
            $q->toSql()
        );
        $this->assertSame([1, 2, 3, 10, 20], $q->getBindings());
    }

    public function testOrNullConditions(): void
    {
        $q = $this->table()->whereNull('deleted_at')->orWhereNull('u.uid')
            ->whereNotNull('email')->orWhereNotNull('phone');

        $this->assertSame(
            'SELECT * FROM "users" WHERE "deleted_at" IS NULL OR "u"."uid" IS NULL AND "email" IS NOT NULL OR "phone" IS NOT NULL',
            $q->toSql()
        );
        $this->assertSame([], $q->getBindings());
    }

    public function testGroupedOrWhereNullForOrderClaim(): void
    {
        $this->pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, utma TEXT, process INTEGER, uid TEXT)');
        $this->pdo->exec("INSERT INTO orders VALUES (1, 'device', 2, ''), (2, 'device', 2, NULL), (3, 'device', 2, 'other'), (4, 'other-device', 2, NULL), (5, 'device', 0, NULL)");
        $q = $this->table('orders')->where('utma', 'device')->where('process', 2)
            ->where(function (QueryBuilder $sub) {
                $sub->where('uid', '')->orWhereNull('uid');
            });

        $this->assertSame(
            'SELECT * FROM "orders" WHERE "utma" = ? AND "process" = ? AND ("uid" = ? OR "uid" IS NULL)',
            $q->toSql()
        );
        $this->assertSame(['device', 2, ''], $q->getBindings());
        $this->assertSame(2, count($q->get()));
        $this->assertSame(2, $q->update(['uid' => 'owner']));
        $this->assertSame(['owner', 'owner', 'other', null, null], $this->pdo->query('SELECT uid FROM orders ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testClosureNestsConditions(): void
    {
        $q = $this->table()
            ->where('active', 1)
            ->where(function (QueryBuilder $sub) {
                $sub->where('role', 'admin')->orWhere('role', 'owner');
            });

        $this->assertSame(
            'SELECT * FROM "users" WHERE "active" = ? AND ("role" = ? OR "role" = ?)',
            $q->toSql()
        );
        $this->assertSame([1, 'admin', 'owner'], $q->getBindings());
    }

    public function testSelectRawReplacesSelectInsteadOfAppending(): void
    {
        $q = $this->table()->select('id', 'name')->selectRaw('COUNT(*) AS total');

        $this->assertSame('SELECT COUNT(*) AS total FROM "users"', $q->toSql());
    }

    public function testQualifiedColumnsAndAliases(): void
    {
        $q = $this->table('users as u')
            ->select('u.id', 'u.name as label')
            ->leftJoin('orders', 'orders.user_id', '=', 'u.id');

        $this->assertSame(
            'SELECT "u"."id", "u"."name" AS "label" FROM "users" AS "u" LEFT JOIN "orders" ON "orders"."user_id" = "u"."id"',
            $q->toSql()
        );
    }

    public function testOrderLimitOffset(): void
    {
        $q = $this->table()->orderBy('created_at', 'desc')->limit(10)->offset(20);

        $this->assertSame('SELECT * FROM "users" ORDER BY "created_at" DESC LIMIT 10 OFFSET 20', $q->toSql());
    }

    public function testForceIndexUsesDriverSyntax(): void
    {
        $q = $this->table()->forceIndex('idx_status')->where('status', 1);

        $this->assertSame('SELECT * FROM "users" INDEXED BY "idx_status" WHERE "status" = ?', $q->toSql());
    }

    public function testWhereRawKeepsExpressionAndBindings(): void
    {
        $q = $this->table()->whereRaw('LENGTH(name) > ?', [5])->where('status', 1);

        $this->assertSame('SELECT * FROM "users" WHERE LENGTH(name) > ? AND "status" = ?', $q->toSql());
        $this->assertSame([5, 1], $q->getBindings());
    }

    public function testInvalidNamesCannotResolveToAnExistingIdentifier(): void
    {
        foreach (['mysql' => '`', 'sqlite' => '"', 'pgsql' => '"'] as $driver => $quote) {
            $this->assertSame("{$quote}app{$quote}.{$quote}users{$quote}", DB::escapeIdentifierForDriver('app.users', $driver));
            foreach (['na`me', 'app..users', 'users;', "name\0", 'an alias', ''] as $name) {
                try {
                    DB::escapeIdentifierForDriver($name, $driver);
                    $this->fail('A malformed identifier was rewritten');
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->table()->where('na`me', 'x');
    }

    public function testSelectSubRejectsUnorderedBindings(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->table()->selectSub(DB::raw('SELECT :value', ['value' => 3]), 'flag');
    }

    public function testSelectSubRejectsImplicitSql(): void
    {
        $this->expectException(\TypeError::class);
        $this->table()->selectSub('SELECT 1', 'flag');
    }

    public static function unexpectedCallback(): never
    {
        throw new \LogicException('An implicit callback ran');
    }

    public function testImplicitCallbacksAreRejectedBeforeDispatch(): void
    {
        foreach ([self::class . '::unexpectedCallback', [self::class, 'unexpectedCallback']] as $callback) {
            foreach (['whereExists', 'whereNotExists'] as $method) {
                try {
                    $this->table()->$method($callback);
                    $this->fail('Expected a rejected callback');
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testSlowWarningsNeverPrintSqlBindingsOrFailureDetails(): void
    {
        Logger::init(enableFileLog: false);
        DB::setSlowThreshold(0.5);
        DB::disableQueryLog();
        ob_start();
        try {
            DB::logQuery("SELECT 'private-literal' WHERE a = ?", ['private-value'], 0.5);
            $this->assertSame([], DB::getQueryLog());
            DB::enableQueryLog();
            DB::logQuery("FAILED: private-error\nprivate-line", ['private-key' => 'private-value'], 1.0);
            DB::logQuery('SELECT ?', ['private-fast'], 0.1);
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $this->assertSame(2, substr_count($output, '[DB SLOW]'));
        $this->assertStringContainsString('500ms', $output);
        $this->assertStringContainsString('FAILED', $output);
        $this->assertStringNotContainsString('private-', $output);
        $this->assertCount(1, DB::getSlowQueries());
        $this->assertSame(['private-key' => 'private-value'], DB::getQueryLog()[0]['bindings']);
    }

    public function testBindingsAreRebuiltOnEveryToSql(): void
    {
        $q = $this->table()->where('a', 1);
        $q->toSql();
        $q->toSql();

        $this->assertSame([1], $q->getBindings());
    }

    public function testLaravelParameterSignaturesAndDefaults(): void
    {
        // select(array), addSelect(array), groupBy(array), orWhere(Closure), whereNull(array),
        // orWhereBetween, whereNotBetween, orderByRaw with bindings, having/orHaving
        $q = $this->table()
            ->select(['id', 'name'])
            ->addSelect(['email'])
            ->whereNull(['deleted_at', 'archived_at'])
            ->orWhere(function (QueryBuilder $sub) {
                $sub->where('role', 'admin')->orWhereBetween('score', [80, 100]);
            })
            ->whereNotBetween('age', [0, 12])
            ->groupBy(['role', 'status'])
            ->having('score', '>', 10)
            ->orHaving('score', 99)
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [1]);

        $this->assertSame(
            'SELECT "id", "name", "email" FROM "users"'
            . ' WHERE "deleted_at" IS NULL AND "archived_at" IS NULL'
            . ' OR ("role" = ? OR "score" BETWEEN ? AND ?)'
            . ' AND "age" NOT BETWEEN ? AND ?'
            . ' GROUP BY "role", "status"'
            . ' HAVING "score" > ? OR "score" = ?'
            . ' ORDER BY CASE WHEN status = ? THEN 0 ELSE 1 END',
            $q->toSql()
        );
        $this->assertSame(['admin', 80, 100, 0, 12, 10, 99, 1], $q->getBindings());
    }
}
