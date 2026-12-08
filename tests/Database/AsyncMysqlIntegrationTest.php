<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Database;

use OmniPHP\Database\AsyncMysqlPdo;
use OmniPHP\Database\DB;
use OmniPHP\Database\Schema;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use PDO;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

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

        Loop::reset();
        $heartbeats = 0;
        $concurrentElapsed = 0.0;
        $results = [];

        try {
            Async::run(static function () use ($host, $port, $user, $pass, $tmpDb, $table, &$heartbeats, &$concurrentElapsed, &$results): void {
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

                self::assertTrue(Schema::hasTable($table));
                self::assertFalse(Schema::hasTable($table . '_missing'));

                $id = DB::table($table)->insertGetId(['name' => 'alice', 'val' => 10]);
                self::assertGreaterThan(0, $id);
                $row = DB::table($table)->where('id', '=', $id)->first();
                self::assertSame('alice', $row['name']);
                self::assertSame(10, (int) $row['val']);

                $stmt = DB::connection()->prepare("SELECT name, val FROM `{$table}` WHERE name = :name AND val >= :min");
                $stmt->execute([':name' => 'alice', ':min' => 5]);
                $namedRow = $stmt->fetch(PDO::FETCH_ASSOC);
                self::assertSame('alice', $namedRow['name']);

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

                $hbId = Loop::scheduler()->repeat(0.02, static function () use (&$heartbeats): void {
                    $heartbeats++;
                });

                try {
                    $started = microtime(true);
                    $futures = [];
                    for ($i = 0; $i < 4; $i++) {
                        $futures[] = Async::spawn(static function () use ($i): int {
                            $stmt = DB::connection()->prepare('SELECT SLEEP(0.15) AS s, ? AS idx');
                            $stmt->execute([$i]);
                            return (int) $stmt->fetch(PDO::FETCH_ASSOC)['idx'];
                        });
                    }
                    foreach ($futures as $f) {
                        $results[] = $f->await();
                    }
                    $concurrentElapsed = microtime(true) - $started;
                } finally {
                    Loop::scheduler()->cancel($hbId);
                    DB::connection()->exec("DROP DATABASE IF EXISTS `{$tmpDb}`");
                    DB::close();
                }
            });

            sort($results);
            self::assertSame([0, 1, 2, 3], $results);
            self::assertGreaterThanOrEqual(4, $heartbeats, 'Heartbeat timers must keep firing during MySQL SLEEP');
            self::assertLessThan(0.5, $concurrentElapsed, "4 x 0.15s queries must run concurrently, took {$concurrentElapsed}s");
        } finally {
            DB::close();
        }
    }
}
