<?php

declare(strict_types=1);

namespace OmniPHP\WebSocket;

use Owner888\Async\Loop;
use Owner888\Server\WebSocket\WebSocketConnection;

/**
 * 通用 WebSocket 服务网关与协议驱动器（原生 `owner888/php-server` Fiber 驱动）。
 */
class Gateway
{
    private static ?string $sweepTimerId = null;
    /** @var class-string<Context>|null 自定义 WebSocket Context 类名 */
    private static ?string $contextClass = null;
    /** @var (callable(WebSocketConnection, string): Context)|null 自定义 WebSocket Context 工厂 */
    private static mixed $contextFactory = null;

    /**
     * @param class-string<Context> $className
     */
    public static function setContextClass(string $className): void
    {
        if (!is_subclass_of($className, Context::class)) {
            throw new \InvalidArgumentException("WebSocket Context class '{$className}' must extend " . Context::class);
        }
        self::$contextClass = $className;
    }

    /**
     * @param callable(WebSocketConnection, string): Context $factory
     */
    public static function setContextFactory(callable $factory): void
    {
        self::$contextFactory = $factory;
    }

    public static function createContext(WebSocketConnection $connection, string $data): Context
    {
        if (self::$contextFactory !== null) {
            return (self::$contextFactory)($connection, $data);
        }
        if (self::$contextClass !== null) {
            return new self::$contextClass($connection, $data);
        }
        return new Context($connection, $data);
    }

    /**
     * 处理单条原生 Fiber WebSocket 连接完整生命周期（可配合 `FiberServer::addWebSocketService()` 使用）。
     *
     * 自动接管：
     * 1. 注册/注销在线连接池（Broadcaster）
     * 2. RFC 6455 协议级 Ping（0x9）刷新活跃时间并自动回 Pong
     * 3. 逐帧封装为 Context 并交给业务分发闭包
     *
     * @param callable(Context): void $messageHandler
     */
    public static function handle(WebSocketConnection $connection, callable $messageHandler): void
    {
        Broadcaster::register($connection);
        $connection->onPing(static function () use ($connection): void {
            Broadcaster::touch($connection);
        });

        try {
            foreach ($connection->messages() as $frame) {
                Broadcaster::touch($connection);
                $ctx = self::createContext($connection, $frame->payload);
                $messageHandler($ctx);
            }
        } finally {
            Broadcaster::unregister($connection);
        }
    }

    /**
     * 初始化定时扫描清理僵尸连接的任务
     */
    public static function initSweeper(int $sweepInterval = 15, int $timeout = Broadcaster::DEFAULT_HEARTBEAT_TIMEOUT): void
    {
        self::stopSweeper();

        self::$sweepTimerId = Loop::scheduler()->repeat((float) $sweepInterval, static function () use ($timeout): void {
            Broadcaster::sweep($timeout);
        });
    }

    /**
     * 停止僵尸连接扫描定时器
     */
    public static function stopSweeper(): void
    {
        if (self::$sweepTimerId !== null) {
            Loop::scheduler()->cancel(self::$sweepTimerId);
            self::$sweepTimerId = null;
        }
    }
}
