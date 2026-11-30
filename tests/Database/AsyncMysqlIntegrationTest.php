<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Database;

use OmniPHP\Database\AsyncMysqlPdo;
use OmniPHP\Database\DB;
use OmniPHP\Database\Schema;
use OmniPHP\Http\ClientLoop;
use PDO;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Workerman\Events\Fiber;
use Workerman\Timer;
use Workerman\Worker;

final class AsyncMysqlIntegrationTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testAsyncMysqlPdoWorksWithQueryBuilderTransactionsAndConcurrentFibers(): void
    {
        $host = getenv('OMNIPHP_MYSQL_TEST_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('Set OMNIPHP_MYSQL_TEST_HOST (and OMNIPHP_MYSQL_TEST_USER / OMNIPHP_MYSQL_TEST_PASS) to run live MySQL tests.');
        }

        $port = (int) (getenv('OMNIPHP_MYSQL_TEST_PORT') ?: 3306);
        $user = getenv('OMNIPHP_MYSQL_TEST_USER') ?: 'root';
        $pass = getenv('OMNIPHP_MYSQL_TEST_PASS');
        $pass = $pass === false ? '' : $pass;
        $tmpDb = 'omniphp_mysql_it_' . getmypid();
        $table = 'items_' . bin2hex(random_bytes(3));

        $loop = new Fiber();
        Worker::$globalEvent = $loop;
        Timer::init($loop);
        ClientLoop::install();

        $heartbeats = 0;
        $concurrentElapsed = 0.0;
        $results = [];

        $loop->delay(0.0, function () use ($loop, $host, $port, $user, $pass, $tmpDb, $table, &$heartbeats, &$concurrentElapsed, &$results): void {
            // 1. Bootstrap temp database
            $admin = new AsyncMysqlPdo([
                'host' => $host,
                'port' => $port,
                'username' => $user,
                'password' => $pass,
            ]);
            self::assertInstanceOf(PDO::class, $admin);
            self::assertSame('mysql', $admin->getAttribute(PDO::ATTR_DRIVER_NAME));
            $admin->exec("CREATE DATABASE IF NOT EXISTS `{$tmpDb}` DEFAULT CHARACTER SET utf8mb4");
            $admin->close();

            // 2. Init OmniPHP DB facade with mysql driver
            DB::init([
                'driver' => 'mysql',
                'host' => $host,
                'port' => $port,
                'username' => $user,
                'password' => $pass,
                'database' => $tmpDb,
                'pool_size' => 8,
            ]);
            self::assertInstanceOf(AsyncMysqlPdo::class, DB::connection());

            DB::connection()->exec("CREATE TABLE `{$table}` (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(128) NOT NULL,
                val INT NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            // 2.5 Schema::hasTable uses `SHOW TABLES LIKE ?`
            self::assertTrue(Schema::hasTable($table));
            self::assertFalse(Schema::hasTable($table . '_missing'));

            // 3. QueryBuilder insertGetId / where / update
            $id = DB::table($table)->insertGetId(['name' => 'alice', 'val' => 10]);
            self::assertGreaterThan(0, $id);
            $row = DB::table($table)->where('id', '=', $id)->first();
            self::assertSame('alice', $row['name']);
            self::assertSame(10, (int) $row['val']);

            // 4. Named parameters
            $stmt = DB::connection()->prepare("SELECT name, val FROM `{$table}` WHERE name = :name AND val >= :min");
            $stmt->execute([':name' => 'alice', ':min' => 5]);
            $namedRow = $stmt->fetch(PDO::FETCH_ASSOC);
            self::assertSame('alice', $namedRow['name']);

            // 5. DB::transaction commit & rollback
            DB::transaction(static function () use ($table): void {
                DB::table($table)->insert(['name' => 'bob', 'val' => 20]);
            });
            self::assertSame(2, DB::table($table)->count());

            try {
                DB::transaction(static function () use ($table): void {
                    DB::table($table)->insert(['name' => 'charlie', 'val' => 30]);
                    throw new \RuntimeException('rollback me');
                });
            } catch (\RuntimeException) {
            }
            self::assertSame(2, DB::table($table)->count());

            // 5.5 Abandoned manual beginTransaction() in a Fiber must release its pool slot on Fiber GC
            $pdo = DB::connection();
            self::assertInstanceOf(AsyncMysqlPdo::class, $pdo);
            (static function () use ($pdo): void {
                $f = new \Fiber(static function () use ($pdo): void {
                    $pdo->beginTransaction();
                    // Intentionally exit Fiber without commit/rollBack
                });
                $f->start();
                unset($f);
            })();
            gc_collect_cycles();
            self::assertSame(2, DB::table($table)->count());

            // 6. Concurrent SLEEP queries across Workerman Fibers + heartbeat timer
            $hbId = Timer::repeat(0.02, static function () use (&$heartbeats): void {
                $heartbeats++;
            });

            $started = microtime(true);
            $done = 0;
            for ($i = 0; $i < 4; $i++) {
                Timer::delay(0.0, static function () use ($i, &$done, &$results, &$concurrentElapsed, $started, $hbId, $tmpDb, $loop): void {
                    $stmt = DB::connection()->prepare('SELECT SLEEP(0.15) AS s, ? AS idx');
                    $stmt->execute([$i]);
                    $results[] = (int) $stmt->fetch(PDO::FETCH_ASSOC)['idx'];
                    if (++$done === 4) {
                        $concurrentElapsed = microtime(true) - $started;
                        Timer::del($hbId);
                        DB::connection()->exec("DROP DATABASE IF EXISTS `{$tmpDb}`");
                        DB::close();
                        $loop->stop();
                    }
                });
            }
        });

        try {
            $loop->run();
            sort($results);
            self::assertSame([0, 1, 2, 3], $results);
            self::assertGreaterThanOrEqual(4, $heartbeats, 'Revolt heartbeat timers must keep firing during MySQL SLEEP');
            self::assertLessThan(0.5, $concurrentElapsed, "4 x 0.15s queries must run concurrently, took {$concurrentElapsed}s");
        } finally {
            Worker::$globalEvent = null;
            DB::close();
        }
    }
}
