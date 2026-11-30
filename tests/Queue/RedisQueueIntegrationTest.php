<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Queue;

use OmniPHP\Cache\Redis;
use OmniPHP\Config;
use OmniPHP\Http\ClientLoop;
use OmniPHP\Queue\Consumer;
use OmniPHP\Queue\HandlerInterface;
use OmniPHP\Queue\RedisQueue;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Workerman\Events\Fiber;
use Workerman\Timer;
use Workerman\Worker;

final class RedisQueueIntegrationTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testAsyncConsumerBlocksWithoutFreezingEventLoopAndProcessesJobs(): void
    {
        $host = getenv('OMNIPHP_REDIS_TEST_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('Set OMNIPHP_REDIS_TEST_HOST (and optional OMNIPHP_REDIS_TEST_PORT) to run live Redis integration tests.');
        }
        $port = (int) (getenv('OMNIPHP_REDIS_TEST_PORT') ?: 6379);

        $loop = new Fiber();
        Worker::$globalEvent = $loop;
        Timer::init($loop);
        ClientLoop::install();

        $tag = 'omniphp_it_' . getmypid() . '_' . bin2hex(random_bytes(3));
        Config::set('cache.redis', ['host' => $host, 'port' => $port, 'database' => 0, 'timeout' => 3.0]);
        Config::set('queue.streams', [
            'default' => [
                'name' => "stream:{$tag}",
                'group' => "group:{$tag}",
                'retry_times' => 1,
                'retry_delay' => 1,
            ],
            'dlq_stream' => "stream:dlq:{$tag}",
            'delayed' => "stream:delayed:{$tag}",
            'read_block_ms' => 2000,
            'claim_idle_ms' => 60000,
        ]);

        class_exists(Consumer::class);
        $handler = new class implements HandlerInterface {
            /** @var list<array<string, mixed>> */
            public static array $received = [];

            public function handle(array $data): void
            {
                self::$received[] = $data;
            }
        };
        $handler::$received = [];
        Config::set('queue.handlers', ['echo' => $handler::class]);

        $heartbeats = 0;
        $startedAt = 0.0;
        $stoppedAt = 0.0;
        $consumer = null;

        $loop->delay(0.0, function () use ($loop, &$consumer, &$heartbeats, &$startedAt, &$stoppedAt, $handler): void {
            Redis::init();
            self::assertTrue(Redis::isConnected());

            $consumer = new Consumer('default');
            $consumer->consume();

            // Heartbeat timer must keep firing while Consumer is suspended in XREADGROUP BLOCK
            $hbId = Timer::repeat(0.02, static function () use (&$heartbeats): void {
                $heartbeats++;
            });

            // Push a job 60ms later — Consumer should wake up immediately (well before 2000ms block)
            Timer::delay(0.06, static function () use (&$startedAt): void {
                $startedAt = microtime(true);
                (new RedisQueue('default'))->push('echo', ['msg' => 'hello-async-redis']);
            });

            // Safety watchdog
            $watchdogId = Timer::delay(3.0, static function () use ($loop, $consumer): void {
                $consumer?->stop();
                $loop->stop();
            });

            // Wait until job is processed, then stop consumer (must cancel BLOCK immediately)
            $pollDone = null;
            $pollDone = Timer::repeat(0.01, static function () use (&$pollDone, $hbId, $watchdogId, $consumer, &$stoppedAt, $handler): void {
                if (count($handler::$received) >= 1) {
                    Timer::del($pollDone);
                    Timer::del($hbId);
                    Timer::del($watchdogId);
                    $stoppedAt = microtime(true);
                    $consumer->stop();
                }
            });
        });

        try {
            $loop->run();
            Worker::$globalEvent = null;
            $stats = $consumer?->getStats();
            self::assertSame([['msg' => 'hello-async-redis']], $handler::$received);
            self::assertSame(1, $stats['processed']);
            self::assertSame(0, $stats['failed']);
            self::assertGreaterThanOrEqual(2, $heartbeats, 'Revolt timers must fire while XREADGROUP BLOCK waits');
            self::assertLessThan(0.5, $stoppedAt - $startedAt, 'XREADGROUP BLOCK must wake immediately when a job arrives');
        } finally {
            Worker::$globalEvent = null;
            Redis::del("stream:{$tag}", "stream:dlq:{$tag}", "stream:delayed:{$tag}");
            Redis::close();
        }
    }
}
