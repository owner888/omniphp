<?php

declare(strict_types=1);

namespace OmniPHP\Http;

use Owner888\Server\Http\ResponseWriter;

/**
 * 轻量级 HTTP/1.1 分块流式响应（Transfer-Encoding: chunked）。
 *
 * 消费任意 PHP Generator / iterable<string>，由 `owner888/php-server` 的 `ResponseWriter::stream()`
 * 原生提供 Fiber 背压与客户端断连早退清理。
 */
final class StreamedResponse
{
    /** @var array<string, string|list<string>> */
    public readonly array $headers;

    /** @var ?iterable<mixed> */
    private ?iterable $chunks;

    /**
     * @param iterable<mixed> $chunks 产出 string / Stringable 的可迭代对象或 Generator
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
     * 将分块流直通写入原生 `ResponseWriter`（带 Fiber 背压与断连中止）。
     */
    public function send(ResponseWriter $writer): void
    {
        $iterable = $this->chunks;
        $this->chunks = null;
        if ($iterable !== null) {
            $writer->stream($iterable, $this->status, $this->headers);
        }
    }

    /**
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
