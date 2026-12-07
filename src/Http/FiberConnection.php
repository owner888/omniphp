<?php

declare(strict_types=1);

namespace OmniPHP\Http;

use Owner888\Server\Http\Request as ServerRequest;
use Owner888\Server\Http\ResponseWriter;
use Stringable;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Chunk;
use Workerman\Protocols\Http\Response;
use Workerman\Protocols\Http\ServerSentEvents;

/**
 * 桥接 `owner888/php-server` 与 OmniPHP 既有 `TcpConnection` 契约的轻量适配器。
 *
 * 让既有 `Router`、`Context`、`StaticServer`、`StreamedResponse` 及直接调用
 * `$connection->send(new Response|Chunk|ServerSentEvents)` 的业务 Handler
 * 无需修改业务代码即可运行在 `owner888/php-server` 的 Fiber 原生背压引擎上。
 */
final class FiberConnection extends TcpConnection
{
    private readonly string $remoteIp;

    private readonly int $remotePort;

    private ?string $abortListenerId = null;

    private int $lastStatusCode = 200;

    public function __construct(
        public readonly ServerRequest $serverRequest,
        public readonly ResponseWriter $writer,
    ) {
        $this->status = self::STATUS_ESTABLISHED;
        [$this->remoteIp, $this->remotePort] = self::parsePeerAddress($serverRequest->remoteAddress);

        $this->abortListenerId = $serverRequest->signal->onAbort(function (): void {
            if ($this->status === self::STATUS_CLOSED) {
                return;
            }
            $this->status = self::STATUS_CLOSED;
            $onClose = $this->onClose;
            if ($onClose !== null) {
                $onClose($this);
            }
        });
    }

    public function lastStatusCode(): int
    {
        return $this->lastStatusCode;
    }

    /**
     * 请求结束时解绑连接级 AbortSignal 监听器，防止 Keep-Alive 长连累积旧请求引用。
     */
    public function detach(): void
    {
        if ($this->abortListenerId !== null) {
            $this->serverRequest->signal->removeListener($this->abortListenerId);
            $this->abortListenerId = null;
        }
    }

    #[\Override]
    public function getRemoteIp(): string
    {
        return $this->remoteIp;
    }

    #[\Override]
    public function getRemotePort(): int
    {
        return $this->remotePort;
    }

    #[\Override]
    public function getStatus(bool $rawOutput = true): int|string
    {
        if ($this->status === self::STATUS_ESTABLISHED && $this->serverRequest->signal->aborted()) {
            $this->status = self::STATUS_CLOSED;
        }
        return parent::getStatus($rawOutput);
    }

    #[\Override]
    public function send(mixed $sendBuffer, bool $raw = false): bool|null
    {
        if ($this->getStatus() !== self::STATUS_ESTABLISHED || $this->writer->isFinished()) {
            return false;
        }

        try {
            if ($sendBuffer instanceof Response) {
                $this->sendWorkermanResponse($sendBuffer);
                return true;
            }

            if ($sendBuffer instanceof Chunk) {
                $wire = (string) $sendBuffer;
                if ($wire === "0\r\n\r\n") {
                    $this->writer->end();
                    return true;
                }
                $crlf = strpos($wire, "\r\n");
                $payload = $crlf !== false ? substr($wire, $crlf + 2, -2) : $wire;
                if ($payload !== '') {
                    $this->writer->write($payload);
                }
                return true;
            }

            if ($sendBuffer instanceof ServerSentEvents) {
                $this->writer->write((string) $sendBuffer);
                return true;
            }

            if (is_string($sendBuffer) || $sendBuffer instanceof Stringable) {
                $bytes = (string) $sendBuffer;
                if (!$this->writer->headersSent()) {
                    $this->writer->send($bytes);
                } elseif ($bytes !== '') {
                    $this->writer->write($bytes);
                }
                return true;
            }

            return false;
        } catch (Throwable) {
            $this->status = self::STATUS_CLOSED;
            return false;
        }
    }

    #[\Override]
    public function close(mixed $data = null, bool $raw = false): void
    {
        if ($data !== null && $this->status === self::STATUS_ESTABLISHED) {
            $this->send($data, $raw);
        }

        if (!$this->writer->isFinished()) {
            try {
                $this->writer->end();
            } catch (Throwable) {
                // 对端可能已关闭
            }
        }

        $this->detach();
        $this->status = self::STATUS_CLOSED;
    }

    private function sendWorkermanResponse(Response $response): void
    {
        $status = $response->getStatusCode();
        $this->lastStatusCode = $status;
        $rawHeaders = $response->getHeaders();
        $headers = self::normalizeHeaderMap($rawHeaders);

        // 1. Response::withFile() 走 php-server 原生常量内存流式文件发送（带 Content-Length + 背压）
        if ($response->file !== null && isset($response->file['file'])) {
            $this->writer->status($status);
            $this->writer->file((string) $response->file['file'], $headers);
            return;
        }

        // 2. 流式头（chunked 或 text/event-stream）：配置状态与头，等待后续 Chunk / ServerSentEvents 帧
        $isChunked = self::hasHeaderValue($headers, 'transfer-encoding', 'chunked');
        $isSse = self::hasHeaderValue($headers, 'content-type', 'text/event-stream');

        if ($isChunked || $isSse) {
            $filtered = self::stripFramingHeaders($headers);
            if ($isSse && !self::hasHeader($filtered, 'x-accel-buffering')) {
                $filtered['X-Accel-Buffering'] = 'no';
            }
            $this->writer->status($status)->withHeaders($filtered);
            // 立即写出响应头（通过 write('') 触发 chunked 响应头落盘，确保 SSE 立刻建流）
            $this->writer->write($response->rawBody());
            return;
        }

        // 3. 普通定长响应
        $this->writer->send($response->rawBody(), $status, self::stripFramingHeaders($headers));
    }

    /**
     * @param array<string|int, mixed> $raw
     * @return array<string, string|list<string>>
     */
    private static function normalizeHeaderMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $name => $value) {
            $key = (string) $name;
            if (is_array($value)) {
                $out[$key] = array_values(array_map(static fn (mixed $v): string => (string) $v, $value));
            } else {
                $out[$key] = (string) $value;
            }
        }
        return $out;
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @return array<string, string|list<string>>
     */
    private static function stripFramingHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $name => $value) {
            $lower = strtolower($name);
            if ($lower === 'content-length' || $lower === 'transfer-encoding') {
                continue;
            }
            $out[$name] = $value;
        }
        return $out;
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    private static function hasHeader(array $headers, string $lowerName): bool
    {
        foreach ($headers as $name => $_) {
            if (strtolower($name) === $lowerName) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    private static function hasHeaderValue(array $headers, string $lowerName, string $needle): bool
    {
        foreach ($headers as $name => $value) {
            if (strtolower($name) !== $lowerName) {
                continue;
            }
            $joined = strtolower(is_array($value) ? implode(',', $value) : $value);
            if (str_contains($joined, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function parsePeerAddress(string $remoteAddress): array
    {
        if ($remoteAddress === '') {
            return ['', 0];
        }
        if (str_starts_with($remoteAddress, '[')) {
            // IPv6: [::1]:54321
            $bracket = strpos($remoteAddress, ']');
            if ($bracket !== false) {
                $ip = substr($remoteAddress, 1, $bracket - 1);
                $port = (int) ltrim(substr($remoteAddress, $bracket + 1), ':');
                return [$ip, $port];
            }
        }
        $colon = strrpos($remoteAddress, ':');
        if ($colon === false) {
            return [$remoteAddress, 0];
        }
        return [substr($remoteAddress, 0, $colon), (int) substr($remoteAddress, $colon + 1)];
    }
}
