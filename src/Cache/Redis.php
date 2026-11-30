<?php

declare(strict_types=1);

namespace OmniPHP\Cache;

use OmniPHP\Config;
use OmniPHP\Http\ClientLoop;
use OmniPHP\Logger;
use Owner888\Async\Async;
use Owner888\Redis\Config as RedisConfig;
use Owner888\Redis\RedisError;
use Owner888\Redis\ServerError;

/**
 * 异步 Redis 门面（基于 owner888/php-redis + Fiber 连接池）
 *
 * 无需 ext-redis C 扩展，在 Workerman Fiber 中全程非阻塞执行；
 * 传输异常时自动做非阻塞指数退避重试，保持原有静态调用与 instance() 兼容。
 */
class Redis
{
    protected static ?AsyncRedisAdapter $redis = null;
    protected static bool $connected = false;
    protected static int $maxRetries = 3;
    protected static int $retryDelay = 100000; // 初始重试延迟（微秒，100ms）
    /** @var array<string, mixed> */
    protected static array $lastConfig = [];

    /**
     * 初始化 Redis 连接（支持直接传入配置数组或从全局 Config 读取）
     *
     * @param array<string, mixed> $config
     */
    public static function init(array $config = []): void
    {
        if (self::$redis !== null && self::$connected) {
            return;
        }

        if ($config !== []) {
            self::$lastConfig = $config;
        } else {
            $config = self::$lastConfig;
        }

        try {
            $host = (string) ($config['host'] ?? (class_exists(Config::class) ? Config::get('cache.redis.host', '127.0.0.1') : '127.0.0.1'));
            $port = (int) ($config['port'] ?? (class_exists(Config::class) ? Config::get('cache.redis.port', 6379) : 6379));
            $password = (string) ($config['password'] ?? (class_exists(Config::class) ? Config::get('cache.redis.password', '') : ''));
            $username = (string) ($config['username'] ?? (class_exists(Config::class) ? Config::get('cache.redis.username', '') : ''));
            $database = (int) ($config['database'] ?? (class_exists(Config::class) ? Config::get('cache.redis.database', 0) : 0));
            $timeout = (float) ($config['timeout'] ?? (class_exists(Config::class) ? Config::get('cache.redis.timeout', 5.0) : 5.0));
            $readTimeout = (float) ($config['read_timeout'] ?? (class_exists(Config::class) ? Config::get('cache.redis.read_timeout', 30.0) : 30.0));
            $poolSize = (int) ($config['pool_size'] ?? (class_exists(Config::class) ? Config::get('cache.redis.pool_size', 16) : 16));
            $tls = (bool) ($config['tls'] ?? (class_exists(Config::class) ? Config::get('cache.redis.tls', false) : false));
            $prefix = (string) ($config['prefix'] ?? '');

            $redisConfig = new RedisConfig(
                host: $host,
                port: $port,
                tls: $tls,
                username: $username !== '' ? $username : null,
                password: $password !== '' ? $password : null,
                database: $database,
                connectTimeout: $timeout,
                readTimeout: $readTimeout,
                poolSize: max(1, $poolSize),
                prefix: $prefix,
            );

            self::$redis = new AsyncRedisAdapter($redisConfig);
            $pong = self::$redis->ping();

            if ($pong === 'PONG' || $pong === true) {
                self::$connected = true;
                Logger::info("Redis 连接成功 (async php-redis) - {$host}:{$port} (DB: {$database})");
            } else {
                self::$connected = false;
                self::$redis->close();
                self::$redis = null;
                Logger::error('Redis PING 测试失败', ['host' => $host, 'port' => $port]);
            }
        } catch (\Throwable $e) {
            self::$connected = false;
            self::$redis?->close();
            self::$redis = null;
            Logger::error('Redis 初始化失败', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }
    }

    /**
     * 重新连接 Redis
     */
    protected static function reconnect(): bool
    {
        try {
            if (self::$redis !== null) {
                try {
                    self::$redis->close();
                } catch (\Throwable) {
                }
            }
            self::$redis = null;
            self::$connected = false;

            self::init(self::$lastConfig);
            return self::$connected;
        } catch (\Throwable $e) {
            self::$connected = false;
            Logger::error('Redis 重连异常', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * 带自动重连的操作执行器（仅对传输错误做非阻塞指数退避重试，ServerError 直接抛出）
     *
     * @param array<string, mixed> $context
     */
    protected static function executeWithRetry(callable $operation, string $operationName, array $context = []): mixed
    {
        $retries = 0;
        $delayUs = self::$retryDelay;

        while ($retries <= self::$maxRetries) {
            try {
                if (!self::isConnected()) {
                    self::init();
                }

                if (!self::isConnected()) {
                    throw new RedisError('Redis 未连接');
                }

                return $operation();
            } catch (ServerError $e) {
                // Redis 服务端业务错误（如 BUSYGROUP / WRONGTYPE），连接本身健康，不重试
                throw $e;
            } catch (RedisError $e) {
                $retries++;
                Logger::warning("Redis {$operationName} 失败，尝试重连 (重试 {$retries}/" . self::$maxRetries . ')', array_merge($context, [
                    'error' => $e->getMessage(),
                    'retry' => $retries,
                ]));

                self::$connected = false;

                if ($retries <= self::$maxRetries) {
                    $delaySeconds = $delayUs / 1_000_000.0;
                    $delayUs *= 2;
                    ClientLoop::run(static fn () => Async::delay($delaySeconds));

                    if (!self::reconnect()) {
                        Logger::error("Redis 重连失败 (重试 {$retries}/" . self::$maxRetries . ')', $context);
                    }
                    continue;
                }

                Logger::error("Redis {$operationName} 最终失败，已达最大重试次数", array_merge($context, [
                    'error' => $e->getMessage(),
                    'retries' => $retries,
                ]));
                throw $e;
            }
        }

        return null;
    }

    /**
     * 获取 Redis 异步适配器实例
     */
    public static function instance(): ?AsyncRedisAdapter
    {
        if (!self::$connected) {
            self::init();
        }
        return self::$redis;
    }

    /**
     * 是否已连接
     */
    public static function isConnected(): bool
    {
        return self::$connected && self::$redis !== null;
    }

    /**
     * 获取值（JSON 自动反序列化）
     */
    public static function get(string $key): mixed
    {
        return self::executeWithRetry(
            static function () use ($key): mixed {
                $value = self::$redis->get($key);
                return $value !== false ? json_decode($value, true) : null;
            },
            'GET',
            ['key' => $key],
        );
    }

    /**
     * 设置值（JSON 自动序列化）
     */
    public static function set(string $key, mixed $value, int $ttl = 3600): bool
    {
        return self::executeWithRetry(
            static fn (): bool => self::$redis->setex($key, $ttl, json_encode($value, JSON_UNESCAPED_UNICODE)),
            'SET',
            ['key' => $key, 'ttl' => $ttl],
        ) ?? false;
    }

    public static function delete(string $key): bool
    {
        return self::executeWithRetry(
            static fn (): bool => self::$redis->del($key) > 0,
            'DELETE',
            ['key' => $key],
        ) ?? false;
    }

    public static function del(string ...$keys): int
    {
        return (int) self::executeWithRetry(
            static fn (): int => self::$redis->del(...$keys),
            'DEL',
            ['keys' => $keys],
        );
    }

    public static function getJson(string $key): mixed
    {
        $val = self::get($key);
        if ($val === null || $val === false) {
            return null;
        }
        return is_array($val) ? $val : json_decode((string) $val, true);
    }

    public static function setJson(string $key, mixed $value, int $ttl = 86400): bool
    {
        return self::set($key, $value, $ttl);
    }

    public static function expire(string $key, int $seconds): bool
    {
        return self::executeWithRetry(
            static fn (): bool => self::$redis->expire($key, $seconds),
            'EXPIRE',
            ['key' => $key, 'seconds' => $seconds],
        ) ?? false;
    }

    public static function exists(string $key): bool
    {
        return self::executeWithRetry(
            static fn (): bool => self::$redis->exists($key) > 0,
            'EXISTS',
            ['key' => $key],
        ) ?? false;
    }

    /** @return list<string> */
    public static function keys(string $pattern): array
    {
        return self::executeWithRetry(
            static fn (): array => self::$redis->keys($pattern),
            'KEYS',
            ['pattern' => $pattern],
        ) ?? [];
    }

    /**
     * 代理所有未定义的静态方法到异步 Redis 适配器
     */
    public static function __callStatic(string $method, array $arguments): mixed
    {
        return self::executeWithRetry(
            static fn (): mixed => self::$redis->$method(...$arguments),
            strtoupper($method),
            ['method' => $method, 'args_count' => count($arguments)],
        );
    }

    /**
     * 关闭连接并清空状态
     */
    public static function close(): void
    {
        if (self::$redis !== null) {
            try {
                self::$redis->close();
            } catch (\Throwable) {
            }
            self::$redis = null;
            self::$connected = false;
        }
    }
}
