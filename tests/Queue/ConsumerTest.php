<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Queue;

use OmniPHP\Config;
use OmniPHP\Queue\Consumer;
use OmniPHP\Queue\HandlerInterface;
use OmniPHP\Queue\RedisQueue;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Workerman\Events\Fiber;
use Workerman\Timer;

final class ConsumerTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testConsumerYieldsBetweenJobsAndStopsPolling(): void
    {
        $loop = new Fiber();
        Timer::init($loop);
        $queue = $this->createMock(RedisQueue::class);
        $queue->method('stats')->willReturn(['mode' => 'streams', 'queue' => 'default', 'stream' => 'stream:test', 'group' => 'group:test']);
        $queue->method('cleanupStaleConsumers')->willReturn(['removed' => 0, 'kept' => 0, 'reclaimed_pending' => 0]);
        $claimed = ['id' => 'claimed', 'job' => 'missing'];
        $fresh = ['id' => 'fresh', 'job' => 'success'];
        $queue->expects(self::once())->method('claimStalePending')->willReturn([$claimed]);
        $queue->expects(self::never())->method('pop');
        $handled = [];
        $heartbeat = false;
        $queue->expects(self::once())->method('failed')->willReturnCallback(function (array $task, string $error) use (&$handled, &$heartbeat): void {
            $handled[] = $task['id'];
            Timer::delay(0, function () use (&$heartbeat): void {
                $heartbeat = true;
            });
        });
        $yieldedBetweenJobs = false;
        $queue->expects(self::once())->method('ack')->with($fresh)->willReturnCallback(function () use (&$handled, &$heartbeat, &$yieldedBetweenJobs): bool {
            $yieldedBetweenJobs = $heartbeat;
            $handled[] = 'fresh';
            return true;
        });

        // HandlerInterface is currently declared in Consumer.php.
        class_exists(Consumer::class);
        $handler = new class implements HandlerInterface {
            public function handle(array $data): void {}
        };
        Config::set('queue.handlers', ['success' => $handler::class]);
        $consumer = new Consumer('default', $queue);
        $polls = 0;
        $queue->expects(self::exactly(2))->method('poll')->willReturnCallback(function () use ($fresh, $consumer, &$polls): ?array {
            if (++$polls === 1) {
                return $fresh;
            }
            Timer::delay(0, $consumer->stop(...));
            return null;
        });
        $consumer->consume();
        $consumer->consume();
        self::assertSame([], $handled);
        $loop->run();

        self::assertTrue($yieldedBetweenJobs, 'The event loop must run between jobs');
        self::assertSame(['claimed', 'fresh'], $handled);
        self::assertSame(1, $consumer->getStats()['failed']);
        self::assertSame(1, $consumer->getStats()['processed']);
    }

    #[RunInSeparateProcess]
    public function testPollingErrorBacksOffWithoutBlockingTimer(): void
    {
        $loop = new Fiber();
        Timer::init($loop);
        $queue = $this->createMock(RedisQueue::class);
        $queue->method('stats')->willReturn(['mode' => 'streams', 'queue' => 'default', 'stream' => 'stream:test', 'group' => 'group:test']);
        $queue->method('cleanupStaleConsumers')->willReturn(['removed' => 0, 'kept' => 0, 'reclaimed_pending' => 0]);
        $queue->method('claimStalePending')->willReturn([]);
        $queue->expects(self::once())->method('poll')->willThrowException(new \RuntimeException('test error'));
        $consumer = new Consumer('default', $queue);
        $consumer->consume();
        $loop->delay(0.03, $consumer->stop(...));
        $loop->run();
        self::assertSame(0, $consumer->getStats()['processed']);
    }
}
