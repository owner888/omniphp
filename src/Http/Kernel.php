<?php

declare(strict_types=1);

namespace OmniPHP\Http;

use Owner888\Server\Http\Request as ServerRequest;
use Owner888\Server\Http\ResponseWriter;

/**
 * HTTP 内核入口（委托给原生 Fiber 内核 `FiberKernel`）。
 */
final class Kernel
{
    public static function handle(ServerRequest $request, ResponseWriter $writer): void
    {
        FiberKernel::handle($request, $writer);
    }
}
