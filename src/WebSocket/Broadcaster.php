<?php

declare(strict_types=1);

namespace OmniPHP\WebSocket;

use Owner888\Server\WebSocket\WebSocketConnection;

/**
 * 通用 WebSocket 连接池与消息广播器（基于 `owner888/php-server` 原生 Fiber WebSocket）。
 *
 * 管理当前 Worker 进程内的活跃连接、UID 路由映射以及心跳超时僵尸连接的主动回收清理。
 */
class Broadcaster
{
    public const int DEFAULT_HEARTBEAT_TIMEOUT = 60; // 默认 60 秒无心跳判定为僵尸死连接

    /** @var array<int, WebSocketConnection> spl_object_id => connection */
    private static array $connections = [];

    /** @var array<int, int> spl_object_id => lastActiveTimestamp */
    private static array $lastActive = [];

    /** @var array<int, int> spl_object_id => uid */
    private static array $connToUid = [];

    /** @var array<int, int> uid => spl_object_id */
    private static array $uidToConnId = [];

    /**
     * 注册客户端连接
     */
    public static function register(WebSocketConnection $connection, ?int $uid = null): void
    {
        $connId = spl_object_id($connection);
        self::$connections[$connId] = $connection;
        self::$lastActive[$connId] = time();
        if ($uid !== null && $uid > 0) {
            self::$connToUid[$connId] = $uid;
            self::$uidToConnId[$uid] = $connId;
        }
    }

    /**
     * 绑定连接与业务用户 UID
     */
    public static function bindUid(WebSocketConnection $connection, int $uid): void
    {
        $connId = spl_object_id($connection);
        self::$connections[$connId] = $connection;
        self::$lastActive[$connId] = time();
        self::$connToUid[$connId] = $uid;
        self::$uidToConnId[$uid] = $connId;
    }

    /**
     * 获取连接绑定的 UID
     */
    public static function uidOf(WebSocketConnection $connection): ?int
    {
        return self::$connToUid[spl_object_id($connection)] ?? null;
    }

    /**
     * 注销连接
     */
    public static function unregister(WebSocketConnection $connection): void
    {
        $connId = spl_object_id($connection);
        $uid = self::$connToUid[$connId] ?? null;
        unset(self::$connections[$connId], self::$lastActive[$connId], self::$connToUid[$connId]);

        if ($uid !== null && (self::$uidToConnId[$uid] ?? null) === $connId) {
            unset(self::$uidToConnId[$uid]);
        }
    }

    /**
     * 刷新连接活跃时间戳
     */
    public static function touch(WebSocketConnection $connection, ?int $timestamp = null): void
    {
        self::$lastActive[spl_object_id($connection)] = $timestamp ?? time();
    }

    /**
     * 向全服所有在线连接广播消息
     *
     * @param array<string, mixed> $data
     */
    public static function broadcast(string $type, array $data): int
    {
        $payload = json_encode([
            'type' => $type,
            'data' => $data,
            'timestamp' => time(),
        ], JSON_UNESCAPED_UNICODE) ?: '{}';

        $sentCount = 0;
        foreach (self::$connections as $conn) {
            if (!$conn->isOpen()) {
                continue;
            }
            try {
                $conn->sendText($payload);
                $sentCount++;
            } catch (\Throwable) {
                self::unregister($conn);
            }
        }

        return $sentCount;
    }

    /**
     * 向指定 UID 的在线用户单播消息
     *
     * @param array<string, mixed> $data
     */
    public static function sendToUid(int $uid, string $type, array $data): bool
    {
        $connId = self::$uidToConnId[$uid] ?? null;
        if ($connId === null || !isset(self::$connections[$connId])) {
            return false;
        }

        $conn = self::$connections[$connId];
        if (!$conn->isOpen()) {
            self::unregister($conn);
            return false;
        }

        $payload = json_encode([
            'type' => $type,
            'data' => $data,
            'timestamp' => time(),
        ], JSON_UNESCAPED_UNICODE) ?: '{}';

        try {
            $conn->sendText($payload);
            return true;
        } catch (\Throwable) {
            self::unregister($conn);
            return false;
        }
    }

    /**
     * 扫描并主动清理超时无心跳的僵尸死连接
     *
     * @return int 清理的连接数量
     */
    public static function sweep(int $timeout = self::DEFAULT_HEARTBEAT_TIMEOUT): int
    {
        $now = time();
        $victims = [];

        foreach (self::$connections as $connId => $conn) {
            $last = self::$lastActive[$connId] ?? 0;
            if ($last > 0 && ($now - $last) > $timeout) {
                $victims[] = $conn;
            }
        }

        foreach ($victims as $conn) {
            self::unregister($conn);
            if ($conn->isOpen()) {
                $conn->close(1001, 'Heartbeat timeout');
            }
        }

        return count($victims);
    }

    public static function count(): int
    {
        return count(self::$connections);
    }

    /**
     * @return array<int, WebSocketConnection>
     */
    public static function allConnections(): array
    {
        return self::$connections;
    }

    public static function reset(): void
    {
        self::$connections = [];
        self::$lastActive = [];
        self::$connToUid = [];
        self::$uidToConnId = [];
    }
}
