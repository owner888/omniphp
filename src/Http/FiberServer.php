<?php

declare(strict_types=1);

namespace OmniPHP\Http;

use Closure;
use OmniPHP\Logger;
use Owner888\Async\AbortSignal;
use Owner888\Async\Async;
use Owner888\Async\Deferred;
use Owner888\Server\Connection;
use Owner888\Server\Http\HttpServer;
use Owner888\Server\Http\Request as ServerRequest;
use Owner888\Server\Http\ResponseWriter;
use Owner888\Server\Process\ServerCli;
use Owner888\Server\Process\ServiceDefinition;
use Owner888\Server\Process\SupervisorConfig;
use Owner888\Server\ServerConfig;
use Owner888\Server\WebSocket\Handshake;
use Owner888\Server\WebSocket\WebSocketConnection;
use Throwable;

/**
 * OmniPHP 原生 Fiber 服务器统一入口（基于 `owner888/php-server`）。
 *
 * - 同端口同时托管 OmniPHP HTTP 路由（经 `FiberKernel`）与 RFC 6455 WebSocket 端点；
 * - 支持在单个 Master 下编排多个命名服务组（多端口 HTTP/WebSocket + 自定义后台 Worker）；
 * - 提供单进程 `serve()`（测试/轻量服务）与多进程 `cli()`（`start [-d] | stop | reload | restart | status`），
 *   自动输出 Workerman 风格启动面板与 `SIGUSR2` 实时进程状态表。
 */
final class FiberServer
{
    /** @var array<string, array{handler: Closure(WebSocketConnection, ServerRequest): void, subprotocol: ?string, maxMessageBytes: int}> */
    private static array $wsRoutes = [];

    /** @var list<ServiceDefinition> */
    private static array $extraServices = [];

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
     * 注册一个自定义多进程服务组（与主 HTTP 服务共享同一个 Master 进程）。
     */
    public static function addService(ServiceDefinition $service): void
    {
        self::$extraServices[] = $service;
    }

    /**
     * 注册额外的独立端口 HTTP 服务组。
     *
     * @param Closure(ServerRequest, ResponseWriter): void $handler
     * @param ?Closure(int): void $onWorkerStart
     * @param ?Closure(Throwable, ?ServerRequest): void $onError
     */
    public static function addHttpService(
        string $name,
        ServerConfig $server,
        Closure $handler,
        int $count = 1,
        string $protocol = 'http',
        ?Closure $onWorkerStart = null,
        ?Closure $onError = null,
    ): void {
        self::$extraServices[] = ServiceDefinition::http(
            name: $name,
            server: $server,
            handler: $handler,
            count: $count,
            protocol: $protocol,
            onWorkerStart: $onWorkerStart,
            onError: $onError ?? self::errorReporter(),
        );
    }

    /**
     * 注册独立端口专用 WebSocket 服务组（自动完成 RFC 6455 握手与关闭清理）。
     *
     * @param Closure(WebSocketConnection, ServerRequest): void $handler
     * @param ?Closure(int): void $onWorkerStart
     */
    public static function addWebSocketService(
        string $name,
        ServerConfig $server,
        Closure $handler,
        int $count = 1,
        ?string $subprotocol = null,
        int $maxMessageBytes = WebSocketConnection::DEFAULT_MAX_MESSAGE_BYTES,
        ?Closure $onWorkerStart = null,
    ): void {
        $wsHttpHandler = static function (ServerRequest $request, ResponseWriter $writer) use (
            $handler,
            $subprotocol,
            $maxMessageBytes,
        ): void {
            if (!Handshake::isUpgradeRequest($request)) {
                $writer->header('Upgrade', 'websocket')
                    ->header('Connection', 'Upgrade')
                    ->text('Upgrade Required', 426);
                return;
            }
            $ws = $writer->upgrade($request, $subprotocol, maxMessageBytes: $maxMessageBytes);
            try {
                $handler($ws, $request);
            } finally {
                if ($ws->isOpen()) {
                    $ws->close(1000);
                }
            }
        };

        self::$extraServices[] = ServiceDefinition::http(
            name: $name,
            server: $server,
            handler: $wsHttpHandler,
            count: $count,
            protocol: 'ws',
            onWorkerStart: $onWorkerStart,
            onError: self::errorReporter(),
        );
    }

    /**
     * 注册自定义裸 TCP 协议服务组（如 MQTT Broker、内部二进制 RPC 等）。
     *
     * @param Closure(Connection, AbortSignal): void $handler
     * @param ?Closure(int): void $onWorkerStart
     * @param ?Closure(Throwable, Connection): void $onError
     */
    public static function addTcpService(
        string $name,
        ServerConfig $server,
        Closure $handler,
        int $count = 1,
        string $protocol = 'tcp',
        ?Closure $onWorkerStart = null,
        ?Closure $onError = null,
    ): void {
        self::$extraServices[] = ServiceDefinition::tcp(
            name: $name,
            server: $server,
            handler: $handler,
            count: $count,
            protocol: $protocol,
            onWorkerStart: $onWorkerStart,
            onError: $onError ?? static function (Throwable $e, Connection $conn): void {
                Logger::error('[FiberServer][TCP] Unhandled ' . $e::class . ': ' . $e->getMessage(), [
                    'peer' => $conn->remoteAddress,
                    'file' => $e->getFile() . ':' . $e->getLine(),
                ]);
            },
        );
    }

    /**
     * 注册自定义常驻后台 Worker 服务组（如队列消费者、定时调度器、MQTT/TCP 守护进程）。
     *
     * @param Closure(int, AbortSignal): void $runner
     * @param ?Closure(int): void $onWorkerStart
     */
    public static function addWorker(
        string $name,
        Closure $runner,
        int $count = 1,
        string $protocol = 'worker',
        ?Closure $onWorkerStart = null,
    ): void {
        self::$extraServices[] = ServiceDefinition::worker(
            name: $name,
            runner: $runner,
            count: $count,
            protocol: $protocol,
            onWorkerStart: $onWorkerStart,
        );
    }

    /**
     * @return list<ServiceDefinition>
     */
    public static function services(): array
    {
        return self::$extraServices;
    }

    public static function clearServices(): void
    {
        self::$extraServices = [];
    }

    /**
     * 挂起当前 Fiber 直到 `$stop` 信号触发（用于纯定时器驱动的后台 Worker 进程）。
     */
    public static function awaitStop(AbortSignal $stop): void
    {
        if ($stop->aborted()) {
            return;
        }

        $done = new Deferred();
        $hook = $stop->onAbort(static function () use ($done): void {
            if (!$done->isComplete()) {
                $done->complete(null);
            }
        });

        try {
            $done->future->await();
        } finally {
            $stop->removeListener($hook);
        }
    }

    /**
     * 统一请求分发闭包：命中已注册 WebSocket 路径且为 Upgrade 请求时升级，否则走 `FiberKernel`。
     *
     * @return Closure(ServerRequest, ResponseWriter): void
     */
    public static function handler(): Closure
    {
        return static function (ServerRequest $request, ResponseWriter $writer): void {
            if (self::$wsRoutes !== [] && isset(self::$wsRoutes[$request->path]) && Handshake::isUpgradeRequest($request)) {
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
     * 默认启动主 OmniPHP HTTP/WS 服务以及通过 `addService()` / `addWebSocketService()` / `addWorker()`
     * 注册的全部附加服务组。
     *
     * @param list<string> $argv
     * @param ?Closure(int): void $onWorkerStart 在主 HTTP Worker fork 后调用（用于初始化 DB/Redis 连接池）
     * @param ?Closure(string): void $onOutput
     */
    public static function cli(
        array $argv,
        ?SupervisorConfig $config = null,
        ?Closure $onWorkerStart = null,
        ?Closure $onOutput = null,
        string $serviceName = 'OmniPHP-HTTP',
        bool $includeDefaultHttp = true,
    ): int {
        $effectiveConfig = $config ?? new SupervisorConfig();
        $allServices = [];

        if ($includeDefaultHttp) {
            $allServices[] = ServiceDefinition::http(
                name: $serviceName,
                server: $effectiveConfig->server,
                handler: self::handler(),
                count: $effectiveConfig->workers,
                protocol: 'http',
                onWorkerStart: $onWorkerStart,
                onError: self::errorReporter(),
            );
        }

        foreach (self::$extraServices as $extra) {
            $allServices[] = $extra;
        }

        return ServerCli::runMulti($argv, $allServices, $effectiveConfig, $onOutput);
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
