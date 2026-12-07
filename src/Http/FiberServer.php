<?php

declare(strict_types=1);

namespace OmniPHP\Http;

use Closure;
use OmniPHP\Logger;
use Owner888\Async\Async;
use Owner888\Server\Http\HttpServer;
use Owner888\Server\Http\Request as ServerRequest;
use Owner888\Server\Http\ResponseWriter;
use Owner888\Server\Process\ServerCli;
use Owner888\Server\Process\SupervisorConfig;
use Owner888\Server\ServerConfig;
use Owner888\Server\WebSocket\Handshake;
use Owner888\Server\WebSocket\WebSocketConnection;
use Throwable;

/**
 * OmniPHP 原生 Fiber 服务器统一入口（基于 `owner888/php-server`）。
 *
 * - 同端口同时托管 OmniPHP HTTP 路由（经 `FiberKernel`）与 RFC 6455 WebSocket 端点；
 * - 提供单进程 `serve()`（测试/轻量服务）与多进程 `cli()`（`start [-d] | stop | reload | restart | status`）。
 */
final class FiberServer
{
    /** @var array<string, array{handler: Closure(WebSocketConnection, ServerRequest): void, subprotocol: ?string, maxMessageBytes: int}> */
    private static array $wsRoutes = [];

    /**
     * 注册同端口 WebSocket 路径端点。
     *
     * @param Closure(WebSocketConnection, ServerRequest): void $handler
     */
    public static function websocket(
        string $path,
        Closure $handler,
        ?string $subprotocol = null,
        int $maxMessageBytes = WebSocketConnection::DEFAULT_MAX_MESSAGE_BYTES,
    ): void {
        self::$wsRoutes[$path] = [
            'handler' => $handler,
            'subprotocol' => $subprotocol,
            'maxMessageBytes' => $maxMessageBytes,
        ];
    }

    public static function clearWebSockets(): void
    {
        self::$wsRoutes = [];
    }

    /**
     * 统一请求分发闭包：命中已注册 WebSocket 路径且为 Upgrade 请求时升级，否则走 `FiberKernel`。
     *
     * @return Closure(ServerRequest, ResponseWriter): void
     */
    public static function handler(): Closure
    {
        return static function (ServerRequest $request, ResponseWriter $writer): void {
            if (isset(self::$wsRoutes[$request->path]) && Handshake::isUpgradeRequest($request)) {
                $route = self::$wsRoutes[$request->path];
                $ws = $writer->upgrade($request, $route['subprotocol'], maxMessageBytes: $route['maxMessageBytes']);
                try {
                    ($route['handler'])($ws, $request);
                } finally {
                    if ($ws->isOpen()) {
                        $ws->close(1000);
                    }
                }
                return;
            }

            FiberKernel::handle($request, $writer);
        };
    }

    /**
     * 构造底层 `HttpServer` 实例（便于嵌入现有 `Async::run` 或测试）。
     */
    public static function create(?ServerConfig $config = null): HttpServer
    {
        return new HttpServer(
            self::handler(),
            $config ?? new ServerConfig(),
            self::errorReporter(),
        );
    }

    /**
     * 以单进程 Fiber 模式阻塞运行服务器。
     */
    public static function serve(?ServerConfig $config = null): void
    {
        Async::run(static function () use ($config): void {
            self::create($config)->serve();
        });
    }

    /**
     * 生产多进程 CLI 入口（支持 `start [-d] | stop | reload | restart [-d] | status`）。
     *
     * @param list<string> $argv
     * @param ?Closure(int): void $onWorkerStart 在每个 Worker fork 后调用（用于初始化 DB/Redis 连接池）
     * @param ?Closure(string): void $onOutput
     */
    public static function cli(
        array $argv,
        ?SupervisorConfig $config = null,
        ?Closure $onWorkerStart = null,
        ?Closure $onOutput = null,
    ): int {
        return ServerCli::run(
            $argv,
            self::handler(),
            $config ?? new SupervisorConfig(),
            $onWorkerStart,
            self::errorReporter(),
            $onOutput,
        );
    }

    /** @return Closure(Throwable, ?ServerRequest): void */
    private static function errorReporter(): Closure
    {
        return static function (Throwable $e, ?ServerRequest $req): void {
            Logger::error('[FiberServer] Unhandled ' . $e::class . ': ' . $e->getMessage(), [
                'path' => $req?->path ?? '',
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        };
    }
}
