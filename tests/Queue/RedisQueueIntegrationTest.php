<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Queue;

use OmniPHP\Cache\Redis;
use OmniPHP\Config;
use OmniPHP\Queue\Consumer;
use OmniPHP\Queue\HandlerInterface;
use OmniPHP\Queue\RedisQueue;
use Owner888\Async\AbortController;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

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

        Loop::reset();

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

        try {
            Async::run(static function () use (&$consumer, &$heartbeats, &$startedAt, &$stoppedAt, $handler): void {
                Redis::init();
                self::assertTrue(Redis::isConnected());

                $abort = new AbortController();
                $consumer = new Consumer('default');
                $consumerFuture = Async::spawn(static fn () => $consumer->run($abort->signal));

                $hbId = Loop::scheduler()->repeat(0.02, static function () use (&$heartbeats): void {
                    $heartbeats++;
                });

                try {
                    Async::delay(0.06);
                    $startedAt = microtime(true);
                    (new RedisQueue('default'))->push('echo', ['msg' => 'hello-async-redis']);

                    $deadline = microtime(true) + 3.0;
                    while (count($handler::$received) < 1 && microtime(true) < $deadline) {
                        Async::delay(0.01);
                    }
                    $stoppedAt = microtime(true);
                    $abort->abort('test done');
                    $consumerFuture->await();
                } finally {
                    Loop::scheduler()->cancel($hbId);
                }
            });

            $stats = $consumer?->getStats();
            self::assertSame([['msg' => 'hello-async-redis']], $handler::$received);
            self::assertSame(1, $stats['processed']);
            self::assertSame(0, $stats['failed']);
            self::assertGreaterThanOrEqual(2, $heartbeats, 'Timers must fire while XREADGROUP BLOCK waits');
            self::assertLessThan(0.5, $stoppedAt - $startedAt, 'XREADGROUP BLOCK must wake immediately when a job arrives');
        } finally {
            Redis::del("stream:{$tag}", "stream:dlq:{$tag}", "stream:delayed:{$tag}");
            Redis::close();
        }
    }
}
