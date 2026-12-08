<?php

declare(strict_types=1);

namespace OmniPHP\Http;

use Closure;
use Fiber;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use Owner888\Async\Scheduler;
use Revolt\EventLoop\Driver;
use Workerman\Events\Fiber as FiberEventLoop;
use Workerman\Worker;

/** Register php-http watchers directly on the current Workerman worker's Revolt driver. */
final class ClientLoop implements Scheduler
{
    private static ?self $adapter = null;

    /** Safe before fork: only a stateless adapter is installed, no driver or socket is opened. */
    public static function install(): void
    {
        Loop::useScheduler(self::$adapter ??= new self());
    }

    public static function run(Closure $request): mixed
    {
        if (Worker::$globalEvent === null) {
            if (Loop::scheduler() instanceof self) {
                // Master 进程在 Worker::runAll() 前（如启动日志告警）允许临时走原生 Loop，结束后恢复无状态适配器。
                Loop::reset();
                try {
                    return Async::run($request);
                } finally {
                    Loop::reset();
                    self::install();
                }
            }
            return Async::run($request);
        }
        self::install();
        if (Fiber::getCurrent() === null) {
            throw new \LogicException('HTTP requests inside Workerman require a Fiber');
        }
        return $request();
    }

    private function driver(): Driver
    {
        $loop = Worker::$globalEvent;
        if (!$loop instanceof FiberEventLoop) {
            throw new \LogicException('php-http requires the active Workerman Fiber event loop');
        }
        return $loop->driver();
    }

    #[\Override]
    public function defer(Closure $callback): void
    {
        $this->driver()->queue($callback);
    }

    #[\Override]
    public function delay(float $seconds, Closure $callback): string
    {
        return $this->driver()->delay($seconds, static fn (string $id) => $callback());
    }

    #[\Override]
    public function repeat(float $seconds, Closure $callback): string
    {
        return $this->driver()->repeat($seconds, static fn (string $id) => $callback());
    }

    #[\Override]
    public function onReadable($stream, Closure $callback): string
    {
        return $this->driver()->onReadable($stream, static fn (string $id, $ready) => $callback($ready));
    }

    #[\Override]
    public function onWritable($stream, Closure $callback): string
    {
        return $this->driver()->onWritable($stream, static fn (string $id, $ready) => $callback($ready));
    }

    #[\Override]
    public function cancel(string $id): void
    {
        $this->driver()->cancel($id);
    }
}
