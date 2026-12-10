<?php

declare(strict_types=1);

namespace OmniPHP\Http;

use Closure;
use Fiber;
use Owner888\Async\Async;

/**
 * 在当前 Fiber 协程内直接执行异步闭包，或在非协程上下文（CLI / 主进程 / 单测）中启动原生 `Async::run()`。
 */
final class ClientLoop
{
    private static ?bool $foreignFiber = null;

    public static function useForeignFiber(bool $enabled = true): void
    {
        self::$foreignFiber = $enabled;
    }

    public static function isForeignFiber(): bool
    {
        return self::$foreignFiber ??= (getenv('OMNIPHP_FOREIGN_FIBER') === '1');
    }

    public static function run(Closure $callback): mixed
    {
        if (!self::isForeignFiber() && Fiber::getCurrent() !== null) {
            return $callback();
        }

        return Async::run($callback);
    }
}
