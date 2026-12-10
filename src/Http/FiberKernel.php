<?php

declare(strict_types=1);

namespace OmniPHP\Http;

use OmniPHP\Database\FiberDatabaseState;
use OmniPHP\Logger;
use Owner888\Server\Http\Request as ServerRequest;
use Owner888\Server\Http\ResponseWriter;
use Throwable;

/**
 * 基于 `owner888/php-server` 的原生 Fiber HTTP 内核（零临时适配层、零请求体二次拷贝）。
 *
 * 直接将 `Owner888\Server\Http\Request` 与 `ResponseWriter` 交给 `Router` / `Context` /
 * `StaticServer` / `StreamedResponse` 与 `RequestLogger`，原生支持流式请求体、流式响应、
 * SSE 与常量内存文件传输。
 */
final class FiberKernel
{
    public static function handle(ServerRequest $request, ResponseWriter $writer): void
    {
        $logEnabled = RequestLogger::isEnabled();
        $startTime = $logEnabled ? microtime(true) : 0.0;

        try {
            $result = Router::dispatch($writer, $request);

            if ($result === null) {
                if (!$writer->isFinished() && $writer->headersSent()) {
                    $writer->end();
                }
                if ($logEnabled) {
                    RequestLogger::end($request, 200, $startTime, $writer);
                }
                return;
            }

            if ($result instanceof StreamedResponse) {
                $result->send($writer);
                if ($logEnabled) {
                    RequestLogger::end($request, $result->getStatusCode(), $startTime, $writer);
                }
                return;
            }

            if ($result instanceof Response) {
                self::writeResponse($writer, $result);
                if ($logEnabled) {
                    RequestLogger::end($request, $result->getStatusCode(), $startTime, $writer);
                }
                return;
            }

            $statusCode = (is_array($result) && isset($result['error'])) ? 404 : 200;
            $payload = is_array($result) ? Context::prepareJsonPayload($result) : $result;
            $writer->send(
                json_encode($payload, Context::jsonEncodeFlags() | JSON_THROW_ON_ERROR),
                $statusCode,
                ['Content-Type' => 'application/json; charset=utf-8'],
            );
            if ($logEnabled) {
                RequestLogger::end($request, $statusCode, $startTime, $writer);
            }
        } catch (Throwable $e) {
            Logger::error('[FiberKernel] Unhandled ' . $e::class . ': ' . $e->getMessage(), [
                'path' => $request->path,
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            if (!$writer->headersSent()) {
                $writer->send(
                    json_encode(['error' => 'Internal Server Error'], JSON_UNESCAPED_UNICODE),
                    500,
                    ['Content-Type' => 'application/json; charset=utf-8'],
                );
            }
            if ($logEnabled) {
                RequestLogger::end($request, 500, $startTime, $writer);
            }
        } finally {
            // HTTP/1.1 Keep-Alive and opt-in HTTP/2 Fiber pools both reuse handler Fibers.
            // Cleanup after the response (including streaming) even when a handler throws.
            FiberDatabaseState::clearCurrent();
        }
    }

    /**
     * 将 `OmniPHP\Http\Response` 值对象写入原生 `ResponseWriter`。
     */
    private static function writeResponse(ResponseWriter $writer, Response $response): void
    {
        $headers = [];
        foreach ($response->getHeaders() as $name => $value) {
            $key = (string) $name;
            $lower = strtolower($key);
            if ($lower === 'content-length' || $lower === 'transfer-encoding') {
                continue;
            }
            $headers[$key] = is_array($value)
                ? array_values(array_map(static fn (mixed $v): string => (string) $v, $value))
                : (string) $value;
        }

        if ($response->file !== null && isset($response->file['file'])) {
            $writer->status($response->getStatusCode());
            $writer->file((string) $response->file['file'], $headers);
            return;
        }

        $writer->send($response->rawBody(), $response->getStatusCode(), $headers);
    }
}
