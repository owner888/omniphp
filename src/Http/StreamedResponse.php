<?php

declare(strict_types=1);

namespace OmniPHP\Http;

use Fiber;
use OmniPHP\Logger;
use Owner888\Async\Deferred;
use Owner888\Server\Http\ResponseWriter;
use RuntimeException;
use Stringable;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Fiber as FiberEventLoop;
use Workerman\Protocols\Http\Chunk;
use Workerman\Protocols\Http\Response;
use Workerman\Worker;

/**
 * 轻量级 HTTP/1.1 分块流式响应（Transfer-Encoding: chunked）。
 *
 * 消费任意 PHP Generator / iterable<string>，内置 Fiber 背压与客户端断连早退清理，
 * 适用于上游代理转发、数据库游标导出等单向数据流场景。
 */
final class StreamedResponse
{
    /** @var array<string, string|list<string>> */
    public readonly array $headers;

    /** @var ?iterable<mixed> */
    private ?iterable $chunks;

    /**
     * @param iterable<mixed> $chunks 产出 string / Stringable / Chunk 的可迭代对象或 Generator
     * @param int $status HTTP 状态码
     * @param array<string, string|list<string>> $headers 响应头
     */
    public function __construct(
        iterable $chunks,
        public readonly int $status = 200,
        array $headers = [],
    ) {
        $this->chunks = $chunks;
        $this->headers = self::normalizeHeaders($headers);
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    /** @return array<string, string|list<string>> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * 将分块流写入 `ResponseWriter`（原生 Fiber 背压直通）或 Workerman `TcpConnection`。
     */
    public function send(TcpConnection|ResponseWriter $connection): void
    {
        if ($connection instanceof ResponseWriter) {
            $iterable = $this->chunks;
            $this->chunks = null;
            if ($iterable !== null) {
                $connection->stream($iterable, $this->status, $this->headers);
            }
            return;
        }

        if ($connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED) {
            return;
        }

        $closed = false;
        $bufferFull = false;
        /** @var ?Deferred<bool> $drainDeferred */
        $drainDeferred = null;

        $prevOnClose = $connection->onClose;
        $prevOnBufferFull = $connection->onBufferFull;
        $prevOnBufferDrain = $connection->onBufferDrain;

        $connection->onClose = static function (TcpConnection $conn) use (&$closed, &$drainDeferred, $prevOnClose): void {
            $closed = true;
            if ($drainDeferred !== null && !$drainDeferred->isComplete()) {
                $drainDeferred->complete(false);
            }
            if ($prevOnClose !== null) {
                $prevOnClose($conn);
            }
        };

        $connection->onBufferFull = static function (TcpConnection $conn) use (&$bufferFull, $prevOnBufferFull): void {
            $bufferFull = true;
            if ($prevOnBufferFull !== null) {
                $prevOnBufferFull($conn);
            }
        };

        $connection->onBufferDrain = static function (TcpConnection $conn) use (&$bufferFull, &$drainDeferred, $prevOnBufferDrain): void {
            $bufferFull = false;
            if ($drainDeferred !== null && !$drainDeferred->isComplete()) {
                $drainDeferred->complete(true);
            }
            if ($prevOnBufferDrain !== null) {
                $prevOnBufferDrain($conn);
            }
        };

        // 移交迭代所有权，确保 finally 中 unset($iterable) 后引用计数立刻归零并触发 Generator::finally
        $iterable = $this->chunks;
        $this->chunks = null;
        if ($iterable === null) {
            return;
        }
        $headersSent = false;
        $completedNormally = false;

        try {
            if ($connection->send(new Response($this->status, $this->headers, '')) === false || $closed) {
                return;
            }
            $headersSent = true;

            foreach ($iterable as $item) {
                if ($closed || $connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED) {
                    break;
                }
                if ($bufferFull && !$this->waitForDrain($drainDeferred, $bufferFull, $closed, $connection)) {
                    break;
                }

                $chunk = self::encodeChunk($item);
                if ($chunk === null) {
                    continue;
                }

                if ($connection->send($chunk) === false) {
                    $closed = true;
                    break;
                }

                // 本次发送触发缓冲满时，在拉取下一块前挂起，实现端到端背压
                if ($bufferFull && !$this->waitForDrain($drainDeferred, $bufferFull, $closed, $connection)) {
                    break;
                }
            }

            $completedNormally = !$closed && $connection->getStatus() === TcpConnection::STATUS_ESTABLISHED;
        } catch (Throwable $e) {
            if (!$headersSent) {
                throw $e;
            }
            Logger::error('[StreamedResponse] 流式发送中途异常: ' . $e->getMessage(), [
                'exception' => $e::class,
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        } finally {
            // 释放本地迭代器引用，及时触发 Generator 内部的 finally 资源清理
            unset($iterable);

            if ($connection->getStatus() !== TcpConnection::STATUS_CLOSED) {
                $connection->onClose = $prevOnClose;
                $connection->onBufferFull = $prevOnBufferFull;
                $connection->onBufferDrain = $prevOnBufferDrain;
            }

            if ($headersSent) {
                if ($completedNormally) {
                    $connection->send(new Chunk(''));
                } elseif (!$closed && $connection->getStatus() === TcpConnection::STATUS_ESTABLISHED) {
                    // 中途异常时不发 0\r\n\r\n 终止块，主动断连避免客户端将半截数据当成完整响应
                    $connection->close();
                }
            }
        }
    }

    /**
     * @param ?Deferred<bool> $drainDeferred
     */
    private function waitForDrain(
        ?Deferred &$drainDeferred,
        bool &$bufferFull,
        bool &$closed,
        TcpConnection $connection,
    ): bool {
        if ($closed || $connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED) {
            return false;
        }
        if (Fiber::getCurrent() === null) {
            return true;
        }
        if (Worker::$globalEvent instanceof FiberEventLoop) {
            ClientLoop::install();
        }

        while ($bufferFull && !$closed && $connection->getStatus() === TcpConnection::STATUS_ESTABLISHED) {
            $drainDeferred = new Deferred();
            $resumed = (bool) $drainDeferred->future->await();
            $drainDeferred = null;
            if (!$resumed) {
                return false;
            }
        }

        return !$closed && $connection->getStatus() === TcpConnection::STATUS_ESTABLISHED;
    }

    private static function encodeChunk(mixed $item): ?Chunk
    {
        if ($item instanceof Chunk) {
            return (string) $item === "0\r\n\r\n" ? null : $item;
        }

        $bytes = match (true) {
            is_string($item) => $item,
            $item instanceof Stringable => (string) $item,
            $item === null => '',
            default => throw new RuntimeException(
                'StreamedResponse expects string|Stringable|Chunk chunks, got ' . get_debug_type($item),
            ),
        };

        return $bytes === '' ? null : new Chunk($bytes);
    }

    /**
     * 规范化 chunked 响应头，剥离 Content-Length 并确保 Workerman 大小写敏感键精确命中。
     *
     * @param array<string, string|list<string>> $headers
     * @return array<string, string|list<string>>
     */
    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        $hasContentType = false;
        $hasAccelBuffering = false;

        foreach ($headers as $name => $value) {
            $lower = strtolower((string) $name);
            if ($lower === 'content-length' || $lower === 'transfer-encoding') {
                continue;
            }
            if ($lower === 'content-type') {
                $hasContentType = true;
                $normalized['Content-Type'] = $value;
                continue;
            }
            if ($lower === 'x-accel-buffering') {
                $hasAccelBuffering = true;
                $normalized['X-Accel-Buffering'] = $value;
                continue;
            }
            $normalized[(string) $name] = $value;
        }

        if (!$hasContentType) {
            $normalized['Content-Type'] = 'application/octet-stream';
        }
        if (!$hasAccelBuffering) {
            $normalized['X-Accel-Buffering'] = 'no';
        }
        $normalized['Transfer-Encoding'] = 'chunked';

        return $normalized;
    }
}
