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
    public static function run(Closure $callback): mixed
    {
        if (Fiber::getCurrent() !== null) {
            return $callback();
        }

        return Async::run($callback);
    }
}
