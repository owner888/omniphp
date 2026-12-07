<?php

declare(strict_types=1);

namespace OmniPHP\Http;

use OmniPHP\Logger;
use Owner888\Server\Http\Request as ServerRequest;
use Owner888\Server\Http\ResponseWriter;
use Throwable;
use Workerman\Protocols\Http\Request as WorkermanRequest;
use Workerman\Protocols\Http\Response;

/**
 * 基于 `owner888/php-server` 的 Fiber 原生 HTTP 内核（对标 Workerman 版 `Kernel`）。
 *
 * 将 `Owner888\Server\Http\Request` / `ResponseWriter` 无缝桥接到 OmniPHP 既有
 * `Router`、`Middleware`、`Context`、`StaticServer`、`StreamedResponse` 与 `RequestLogger`，
 * 业务 Handler 零代码修改即可运行在 `owner888/php-server` 上。
 */
final class FiberKernel
{
    public static function handle(ServerRequest $request, ResponseWriter $writer): void
    {
        $conn = new FiberConnection($request, $writer);
        $wmRequest = self::toWorkermanRequest($request, $conn);
        $startTime = RequestLogger::start($wmRequest);

        try {
            $result = Router::dispatch($conn, $wmRequest);

            if ($result === null) {
                if (!$writer->isFinished() && $writer->headersSent()) {
                    $writer->end();
                }
                RequestLogger::end($wmRequest, $conn->lastStatusCode(), $startTime, $conn);
                return;
            }

            if ($result instanceof Response) {
                $conn->send($result);
                RequestLogger::end($wmRequest, $result->getStatusCode(), $startTime, $conn);
                return;
            }

            if ($result instanceof StreamedResponse) {
                $result->send($conn);
                RequestLogger::end($wmRequest, $result->getStatusCode(), $startTime, $conn);
                return;
            }

            $statusCode = (is_array($result) && isset($result['error'])) ? 404 : 200;
            $payload = is_array($result) ? Context::stripNulls($result) : $result;
            $writer->send(
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
                $statusCode,
                ['Content-Type' => 'application/json; charset=utf-8'],
            );
            RequestLogger::end($wmRequest, $statusCode, $startTime, $conn);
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
            RequestLogger::end($wmRequest, 500, $startTime, $conn);
        } finally {
            $conn->detach();
        }
    }

    /**
     * 将 `owner888/php-server` 的流式 Request 适配为 Workerman Request，保持既有 Context API 100% 兼容。
     */
    private static function toWorkermanRequest(ServerRequest $request, FiberConnection $conn): WorkermanRequest
    {
        $body = $request->body->all();
        $head = "{$request->method} {$request->target} HTTP/{$request->protocolVersion}\r\n";

        foreach ($request->headers as $name => $values) {
            // body 已由 php-server 解码完毕，移除 chunked 头并统一写精确 Content-Length
            if ($name === 'transfer-encoding' || $name === 'content-length') {
                continue;
            }
            foreach ($values as $value) {
                $head .= "{$name}: {$value}\r\n";
            }
        }

        if ($body !== '') {
            $head .= 'content-length: ' . strlen($body) . "\r\n";
        }

        $wmRequest = new WorkermanRequest($head . "\r\n" . $body);
        $wmRequest->connection = $conn;
        return $wmRequest;
    }
}
