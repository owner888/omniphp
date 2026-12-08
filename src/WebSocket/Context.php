<?php

declare(strict_types=1);

namespace OmniPHP\WebSocket;

use Owner888\Server\WebSocket\WebSocketConnection;

/**
 * WebSocket 请求与事件上下文（基于 `owner888/php-server` 原生 Fiber WebSocket）。
 *
 * 封装 WebSocket 全双工交互周期的底层连接、报文载荷、会话绑定与应答通道，
 * 原生支持纯内存极速单元测试 Mock。
 */
class Context
{
    /** @var array<string, mixed> */
    protected array $data = [];
    /** @var array<string, mixed> */
    protected array $attributes = [];
    public readonly float $timestamp;

    /** @var list<string> 测试捕获的出站消息日志 */
    public array $sentMessages = [];

    /**
     * @param array<string, mixed> $parsedData
     */
    public function __construct(
        public readonly ?WebSocketConnection $connection = null,
        public readonly string $raw = '',
        array $parsedData = [],
        protected ?int $mockUid = null
    ) {
        $this->timestamp = microtime(true);
        $this->data = !empty($parsedData) ? $parsedData : (json_decode($raw, true) ?: []);
    }

    /**
     * 极速单元测试 / 纯内存 Mock 实例
     *
     * @param array<string, mixed> $payload
     */
    public static function mock(array $payload = [], ?int $uid = null): static
    {
        return new static(
            connection: null,
            raw: json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '',
            parsedData: $payload,
            mockUid: $uid
        );
    }

    public function action(): string
    {
        return (string) ($this->data['action'] ?? $this->data['type'] ?? '');
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->data;
    }

    public function uid(): ?int
    {
        if ($this->mockUid !== null) {
            return $this->mockUid;
        }

        if ($this->connection === null) {
            return null;
        }

        return Broadcaster::uidOf($this->connection);
    }

    public function bindUid(int $uid): static
    {
        $this->mockUid = $uid;
        if ($this->connection !== null) {
            Broadcaster::bindUid($this->connection, $uid);
        }
        return $this;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function emit(string $type, array $data = []): bool
    {
        $payload = json_encode([
            'type' => $type,
            'data' => $data,
            'timestamp' => time(),
        ], JSON_UNESCAPED_UNICODE) ?: '';

        if ($this->connection !== null) {
            if (!$this->connection->isOpen()) {
                return false;
            }
            $this->connection->sendText($payload);
            return true;
        }

        $this->sentMessages[] = $payload;
        return true;
    }

    public function error(string $message, int $code = -1): bool
    {
        return $this->emit('error', [
            'code' => $code,
            'message' => $message,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function broadcast(string $type, array $data = []): int
    {
        return Broadcaster::broadcast($type, $data);
    }

    public function set(string $key, mixed $value): static
    {
        $this->attributes[$key] = $value;
        return $this;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->attributes);
    }

    public function raw(): string
    {
        return $this->raw;
    }

    public function connection(): ?WebSocketConnection
    {
        return $this->connection;
    }
}
