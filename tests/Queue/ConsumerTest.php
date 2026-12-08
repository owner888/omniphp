<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Queue;

use OmniPHP\Config;
use OmniPHP\Queue\Consumer;
use OmniPHP\Queue\HandlerInterface;
use OmniPHP\Queue\RedisQueue;
use Owner888\Async\AbortController;
use Owner888\Async\AbortSignal;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ConsumerTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testConsumerUsesBlockingPopWithAbortSignalAndYieldsBetweenJobs(): void
    {
        Loop::reset();
        $queue = $this->createMock(RedisQueue::class);
        $queue->method('stats')->willReturn(['mode' => 'streams', 'queue' => 'default', 'stream' => 'stream:test', 'group' => 'group:test']);
        $queue->method('cleanupStaleConsumers')->willReturn(['removed' => 0, 'kept' => 0, 'reclaimed_pending' => 0]);
        $claimed = ['id' => 'claimed', 'job' => 'missing'];
        $fresh = ['id' => 'fresh', 'job' => 'success'];
        $queue->expects(self::once())->method('claimStalePending')->willReturn([$claimed]);
        $handled = [];
        $heartbeat = false;
        $queue->expects(self::once())->method('failed')->willReturnCallback(function (array $task, string $error) use (&$handled, &$heartbeat): void {
            $handled[] = $task['id'];
            Loop::scheduler()->delay(0.0, function () use (&$heartbeat): void {
                $heartbeat = true;
            });
        });
        $yieldedBetweenJobs = false;
        $queue->expects(self::once())->method('ack')->with($fresh)->willReturnCallback(function () use (&$handled, &$heartbeat, &$yieldedBetweenJobs): bool {
            $yieldedBetweenJobs = $heartbeat;
            $handled[] = 'fresh';
            return true;
        });

        class_exists(Consumer::class);
        $handler = new class implements HandlerInterface {
            public function handle(array $data): void {}
        };
        Config::set('queue.handlers', ['success' => $handler::class]);
        $consumer = new Consumer('default', $queue);
        $pops = 0;
        $seenSignal = null;
        $queue->expects(self::exactly(2))->method('pop')->willReturnCallback(function (int $timeout, ?AbortSignal $signal) use ($fresh, $consumer, &$pops, &$seenSignal): ?array {
            $seenSignal = $signal;
            if (++$pops === 1) {
                return $fresh;
            }
            Loop::scheduler()->delay(0.0, $consumer->stop(...));
            return null;
        });
        $consumer->consume();
        $consumer->consume();
        self::assertSame([], $handled);
        Loop::get()->run();

        self::assertInstanceOf(AbortSignal::class, $seenSignal);
        self::assertTrue($seenSignal->aborted(), 'stop() must abort the consumer signal');
        self::assertTrue($yieldedBetweenJobs, 'The event loop must run between jobs');
        self::assertSame(['claimed', 'fresh'], $handled);
        self::assertSame(1, $consumer->getStats()['failed']);
        self::assertSame(1, $consumer->getStats()['processed']);
    }

    #[RunInSeparateProcess]
    public function testPopErrorBacksOffWithoutBlockingTimer(): void
    {
        Loop::reset();
        $queue = $this->createMock(RedisQueue::class);
        $queue->method('stats')->willReturn(['mode' => 'streams', 'queue' => 'default', 'stream' => 'stream:test', 'group' => 'group:test']);
        $queue->method('cleanupStaleConsumers')->willReturn(['removed' => 0, 'kept' => 0, 'reclaimed_pending' => 0]);
        $queue->method('claimStalePending')->willReturn([]);
        $queue->expects(self::once())->method('pop')->willThrowException(new \RuntimeException('test error'));
        $consumer = new Consumer('default', $queue);
        $consumer->consume();
        Loop::scheduler()->delay(0.03, $consumer->stop(...));
        Loop::get()->run();
        self::assertSame(0, $consumer->getStats()['processed']);
    }

    #[RunInSeparateProcess]
    public function testRunOverNativeFiberStopsImmediatelyOnAbortSignal(): void
    {
        Loop::reset();
        $queue = $this->createMock(RedisQueue::class);
        $queue->method('stats')->willReturn(['mode' => 'streams', 'queue' => 'default', 'stream' => 'stream:test', 'group' => 'group:test']);
        $queue->method('cleanupStaleConsumers')->willReturn(['removed' => 0, 'kept' => 0, 'reclaimed_pending' => 0]);
        $queue->method('claimStalePending')->willReturn([]);

        class_exists(Consumer::class);
        $handler = new class implements HandlerInterface {
            public function handle(array $data): void {}
        };
        Config::set('queue.handlers', ['ok' => $handler::class]);

        $fresh = ['id' => 'fiber-job-1', 'job' => 'ok'];
        $queue->expects(self::once())->method('ack')->with($fresh)->willReturn(true);

        $abort = new AbortController();
        $pops = 0;
        $queue->expects(self::exactly(2))->method('pop')->willReturnCallback(function (int $timeout, ?AbortSignal $signal) use ($fresh, $abort, &$pops): ?array {
            if (++$pops === 1) {
                return $fresh;
            }
            $abort->abort('SIGTERM');
            return null;
        });

        $consumer = new Consumer('default', $queue);
        Async::run(static function () use ($consumer, $abort): void {
            $consumer->run($abort->signal);
        });

        self::assertSame(1, $consumer->getStats()['processed']);
        self::assertSame(0, $consumer->getStats()['failed']);
    }
}
