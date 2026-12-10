<?php

declare(strict_types=1);

/**
 * HTTP 上下文（类似 Gin 的 Context）
 *
 * 封装原生 `owner888/php-server` 请求与响应写器，提供便捷的参数、Cookie、视图、JSON/流式/SSE/文件输出 API。
 */

namespace OmniPHP\Http;

use OmniPHP\View\ViewEngine;
use Owner888\Async\AbortSignal;
use Owner888\Server\Connection;
use Owner888\Server\Http\Request as ServerRequest;
use Owner888\Server\Http\RequestBody;
use Owner888\Server\Http\ResponseWriter;

class Context
{
    private ResponseWriter $writer;
    private ServerRequest $request;
    private array $params;
    private array $data = [];
    private bool $aborted = false;
    private ?ViewEngine $viewEngine = null;
    private ?int $pendingStatus = null;
    private ?string $cachedRawBody = null;
    /** @var ?array<string, mixed> */
    private ?array $cachedPost = null;
    /** @var ?array<string, mixed> */
    private ?array $cachedFiles = null;
    /** @var ?object 延迟创建的临时上传文件清理守卫（普通请求零 __destruct 开销） */
    private ?object $tempUploadGuard = null;
    /** @var ?array<string, string> */
    private ?array $cachedCookies = null;

    public function __construct(
        ResponseWriter $writer,
        ServerRequest $request,
        array $params = [],
    ) {
        $this->writer = $writer;
        $this->request = $request;
        $this->params = $params;
    }

    /**
     * 构造纯内存 ServerRequest（供单元测试 / 离线路由分发使用）。
     *
     * @param array<string, mixed> $query
     * @param array<string, string|list<string>> $headers
     */
    public static function createRequest(
        string $method = 'GET',
        string $path = '/',
        array $query = [],
        array $headers = [],
        string $body = '',
        string $remoteAddress = '127.0.0.1:0',
        ?AbortSignal $signal = null,
    ): ServerRequest {
        $upperMethod = strtoupper($method);
        if (str_contains($path, '?')) {
            [$path, $rawQs] = explode('?', $path, 2);
            parse_str($rawQs, $parsedQs);
            $query = array_merge($parsedQs, $query);
        }
        $queryString = $query !== [] ? http_build_query($query) : '';
        $target = $queryString !== '' ? "{$path}?{$queryString}" : $path;

        $normHeaders = ['host' => ['127.0.0.1:8080']];
        foreach ($headers as $k => $v) {
            $normHeaders[strtolower((string) $k)] = is_array($v)
                ? array_values(array_map(static fn (mixed $item): string => (string) $item, $v))
                : [(string) $v];
        }

        return new ServerRequest(
            method: $upperMethod,
            target: $target,
            path: $path,
            queryString: $queryString,
            query: $query,
            protocolVersion: '1.1',
            headers: $normHeaders,
            body: RequestBody::fromString($body),
            remoteAddress: $remoteAddress,
            signal: $signal ?? AbortSignal::never(),
        );
    }

    /**
     * 创建写入 php://memory 的原生 ResponseWriter（供单元测试捕获原始 HTTP 报文）。
     *
     * @param resource|null $sink 可选接收底层内存流句柄，便于 rewind() + stream_get_contents() 断言
     */
    public static function createMemoryWriter(mixed &$sink = null): ResponseWriter
    {
        $sink = fopen('php://memory', 'r+');
        return new ResponseWriter(new Connection($sink, '127.0.0.1:0'));
    }

    /**
     * 极速单元测试 / 纯内存 Mock 实例
     *
     * @param array<string, mixed> $inputs
     * @param array<string, string> $headers
     */
    public static function mock(array $inputs = [], array $headers = [], string $method = 'GET', string $path = '/'): static
    {
        $upperMethod = strtoupper($method);
        $query = $upperMethod === 'GET' ? $inputs : [];
        $body = '';
        if ($inputs !== [] && $upperMethod !== 'GET') {
            $body = http_build_query($inputs);
            $headers['Content-Type'] ??= 'application/x-www-form-urlencoded';
        }

        $request = self::createRequest(
            method: $upperMethod,
            path: $path,
            query: $query,
            headers: $headers,
            body: $body,
        );
        $writer = self::createMemoryWriter();

        return new static($writer, $request);
    }

    // ===================================
    // 请求参数访问
    // ===================================

    public function param(string $key, mixed $default = null): mixed
    {
        return $this->params[$key] ?? $default;
    }

    public function params(): array
    {
        return $this->params;
    }

    public function query(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? $this->request->query : ($this->request->query[$key] ?? $default);
    }

    public function post(?string $key = null, mixed $default = null): mixed
    {
        $post = $this->parseServerPost();
        return $key === null ? $post : ($post[$key] ?? $default);
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $value = $this->post($key);
        if ($value !== null) {
            return $value;
        }

        $value = $this->query($key);
        if ($value !== null) {
            return $value;
        }

        $jsonBody = $this->jsonBody();
        if (is_array($jsonBody) && isset($jsonBody[$key])) {
            return $jsonBody[$key];
        }

        return $default;
    }

    public function all(): array
    {
        $data = [];

        $get = $this->query();
        if (is_array($get)) {
            $data = array_merge($data, $get);
        }

        $post = $this->post();
        if (is_array($post)) {
            $data = array_merge($data, $post);
        }

        $json = $this->jsonBody();
        if (is_array($json)) {
            $data = array_merge($data, $json);
        }

        return $data;
    }

    public function rawBody(): string
    {
        return $this->cachedRawBody ??= $this->request->body->all();
    }

    public function requestBody(): RequestBody
    {
        return $this->request->body;
    }

    public function jsonBody(): mixed
    {
        $body = $this->rawBody();
        return $body !== '' ? json_decode($body, true) : null;
    }

    public function header(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            $flat = [];
            foreach ($this->request->headers as $name => $values) {
                $flat[$name] = $values[0] ?? '';
            }
            return $flat;
        }
        return $this->request->header($key, is_string($default) ? $default : null) ?? $default;
    }

    public function host(bool $withoutPort = false): string
    {
        $host = (string) ($this->header('host') ?? '127.0.0.1');
        if (!$withoutPort) {
            return $host;
        }
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');
            return $end !== false ? substr($host, 0, $end + 1) : $host;
        }
        $colon = strpos($host, ':');
        return $colon !== false ? substr($host, 0, $colon) : $host;
    }

    public function queryString(): string
    {
        return $this->request->queryString;
    }

    /**
     * 获取上传文件列表（原生解析 multipart/form-data）。
     *
     * @return mixed 未传 $key 返回全部上传文件数组；传 $key 返回对应文件信息或 null
     */
    public function files(?string $key = null): mixed
    {
        $this->parseServerPost();
        $files = $this->cachedFiles ?? [];
        return $key === null ? $files : ($files[$key] ?? null);
    }

    /**
     * 兼容注入手工解析的文件数组（如自定义边界 multipart）。
     *
     * @param array<string, mixed> $files
     */
    public function setUploadedFiles(array $files): void
    {
        $this->cachedFiles = $files;
    }

    public function method(): string
    {
        return $this->request->method;
    }

    public function path(): string
    {
        return $this->request->path;
    }

    public function uri(): string
    {
        return $this->request->target;
    }

    public function cookie(?string $key = null, mixed $default = null): mixed
    {
        $cookies = $this->parseServerCookies();
        return $key === null ? $cookies : ($cookies[$key] ?? $default);
    }

    public function ip(): string
    {
        $realIp = $this->header('x-real-ip');
        if (is_string($realIp) && $realIp !== '') {
            return $realIp;
        }
        return self::extractPeerIp($this->request->remoteAddress);
    }

    public function countryCode(): string
    {
        return (string) ($this->header('x-real-country-short') ?? '');
    }

    public function signal(): AbortSignal
    {
        return $this->request->signal;
    }

    // ===================================
    // 视图渲染
    // ===================================

    public function view(string $template, array $data = []): string
    {
        if ($this->viewEngine === null) {
            $this->viewEngine = new ViewEngine();
        }

        return $this->viewEngine->assign($data)->fetch($template);
    }

    public function render(string $template, array $data = [], int $status = 200): void
    {
        $html = $this->view($template, $data);
        $this->html($html, $status);
    }

    // ===================================
    // 响应方法
    // ===================================

    private const JSON_HEADERS = ['Content-Type' => 'application/json; charset=utf-8'];

    private static bool $prettyJson = false;
    private static bool $stripNullsEnabled = true;
    private static ?bool $hasSendJsonRaw = null;

    public static function setPrettyJson(bool $enabled): void
    {
        self::$prettyJson = $enabled;
    }

    public static function isPrettyJson(): bool
    {
        return self::$prettyJson;
    }

    public static function setStripNulls(bool $enabled): void
    {
        self::$stripNullsEnabled = $enabled;
    }

    public static function isStripNullsEnabled(): bool
    {
        return self::$stripNullsEnabled;
    }

    public static function jsonEncodeFlags(): int
    {
        return self::$prettyJson
            ? (JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
            : JSON_UNESCAPED_UNICODE;
    }

    /** @param array<mixed> $data @return array<mixed> */
    public static function prepareJsonPayload(array $data): array
    {
        return self::$stripNullsEnabled ? self::stripNulls($data) : $data;
    }

    public function json(array $data, int $status = 200, array $headers = []): void
    {
        $payload = self::$stripNullsEnabled ? self::stripNulls($data) : $data;
        $encoded = (string) json_encode(
            $payload,
            self::$prettyJson ? (JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : JSON_UNESCAPED_UNICODE,
        );
        if ($status === 200 && $headers === []) {
            self::$hasSendJsonRaw ??= method_exists(ResponseWriter::class, 'sendJsonRaw');
            if (self::$hasSendJsonRaw) {
                $this->writer->sendJsonRaw($encoded);
                $this->aborted = true;
                return;
            }
        }
        $this->send(
            $status,
            $headers === [] ? self::JSON_HEADERS : array_merge(self::JSON_HEADERS, $headers),
            $encoded,
        );
    }

    public static function stripNulls(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (is_array($value)) {
                $result[$key] = $value === [] ? $value : self::stripNulls($value);
            } else {
                $result[$key] = $value;
            }
        }
        return $result;
    }

    public function text(string $text, int $status = 200, array $headers = []): void
    {
        $this->send(
            $status,
            array_merge([
                'Content-Type' => 'text/plain; charset=utf-8',
            ], $headers),
            $text,
        );
    }

    public function html(string $html, int $status = 200, array $headers = []): void
    {
        $this->send(
            $status,
            array_merge([
                'Content-Type' => 'text/html; charset=utf-8',
            ], $headers),
            $html,
        );
    }

    public function status(int $code): static
    {
        $this->pendingStatus = $code;
        return $this;
    }

    public function getPendingStatus(): ?int
    {
        return $this->pendingStatus;
    }

    public function send(int $status, array $headers, string $body): void
    {
        $this->writer->send($body, $status, $headers);
        $this->aborted = true;
    }

    /**
     * @param iterable<mixed> $chunks
     * @param array<string, string|list<string>> $headers
     */
    public function stream(iterable $chunks, int $status = 200, array $headers = []): void
    {
        $this->writer->stream($chunks, $status, $headers);
        $this->aborted = true;
    }

    /**
     * @param iterable<mixed> $events
     * @param array<string, string|list<string>> $headers
     */
    public function sse(iterable $events, array $headers = [], int $status = 200): void
    {
        $this->writer->sse($events, $headers, $status);
        $this->aborted = true;
    }

    public function redirect(string $url, int $status = 302): void
    {
        $this->send($status, ['Location' => $url], '');
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function file(string $filepath, array $headers = []): void
    {
        if (!is_file($filepath) || !is_readable($filepath)) {
            $this->json(['error' => 'File not found'], 404);
            return;
        }

        $this->writer->file($filepath, $headers);
        $this->aborted = true;
    }

    // ===================================
    // 快捷响应方法
    // ===================================

    public function success(array $data = [], string $message = 'Success'): void
    {
        $this->json([
            'success' => true,
            'data'    => $data,
            'error'   => null,
            'meta'    => [
                'timestamp' => date('Y-m-d H:i:s'),
                'message'   => $message,
            ],
        ]);
    }

    public function error(string $message, int $status = 400, mixed $details = null, ?int $code = null): void
    {
        $errorCode = $code ?? ApiCode::fromHttpStatus($status);

        $this->json([
            'success' => false,
            'data'    => null,
            'error'   => [
                'code'    => $errorCode,
                'message' => $message,
                'details' => $details,
            ],
            'meta'    => [
                'timestamp' => date('Y-m-d H:i:s'),
            ],
        ], $status);
    }

    public function notFound(string $message = 'Not Found'): void
    {
        $this->error($message, 404);
    }

    public function unauthorized(string $message = 'Unauthorized'): void
    {
        $this->error($message, 401);
    }

    public function forbidden(string $message = 'Forbidden'): void
    {
        $this->error($message, 403);
    }

    public function serverError(string $message = 'Internal Server Error'): void
    {
        $this->error($message, 500);
    }

    // ===================================
    // 中间件数据传递 & 流程控制
    // ===================================

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return isset($this->data[$key]);
    }

    public function abort(int $status = 500, string $message = ''): void
    {
        if ($message !== '') {
            $this->error($message, $status);
        }
        $this->aborted = true;
    }

    public function isAborted(): bool
    {
        return $this->aborted;
    }

    // ===================================
    // 原始对象访问
    // ===================================

    public function connection(): ResponseWriter
    {
        return $this->writer;
    }

    public function writer(): ResponseWriter
    {
        return $this->writer;
    }

    public function request(): ServerRequest
    {
        return $this->request;
    }

    /** @return array<string, mixed> */
    private function parseServerPost(): array
    {
        if ($this->cachedPost !== null) {
            return $this->cachedPost;
        }
        $this->cachedPost = [];
        $this->cachedFiles = [];
        $contentType = (string) ($this->header('content-type') ?? '');
        $lowerCt = strtolower($contentType);
        if (str_contains($lowerCt, 'application/x-www-form-urlencoded')) {
            parse_str($this->rawBody(), $parsed);
            $this->cachedPost = $parsed;
        } elseif (str_contains($lowerCt, 'multipart/form-data')) {
            $this->parseMultipart($contentType, $this->rawBody());
        } elseif (str_contains($lowerCt, 'json')) {
            $decoded = json_decode($this->rawBody(), true);
            $this->cachedPost = is_array($decoded) ? $decoded : [];
        }
        return $this->cachedPost;
    }

    private function parseMultipart(string $contentType, string $rawBody): void
    {
        if (!preg_match('/boundary=(?:"([^"]+)"|([^;\s]+))/i', $contentType, $m)) {
            return;
        }
        $boundary = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
        if ($boundary === '') {
            return;
        }

        $parts = explode('--' . $boundary, $rawBody);
        array_shift($parts);

        foreach ($parts as $part) {
            if ($part === '' || str_starts_with($part, '--')) {
                continue;
            }
            $part = ltrim($part, "\r\n");
            $sep = strpos($part, "\r\n\r\n");
            if ($sep === false) {
                continue;
            }

            $rawHeaders = substr($part, 0, $sep);
            $body = substr($part, $sep + 4);
            if (str_ends_with($body, "\r\n")) {
                $body = substr($body, 0, -2);
            }

            $partHeaders = [];
            foreach (explode("\r\n", $rawHeaders) as $line) {
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $partHeaders[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
                }
            }

            $disposition = $partHeaders['content-disposition'] ?? '';
            if (!preg_match('/\bname="([^"]+)"/', $disposition, $nm)) {
                continue;
            }
            $fieldName = $nm[1];

            if (preg_match('/\bfilename="([^"]*)"/', $disposition, $fm)) {
                $fileName = $fm[1];
                $tmpPath = tempnam(sys_get_temp_dir(), 'omniphp_up_');
                if ($tmpPath === false) {
                    continue;
                }
                file_put_contents($tmpPath, $body);
                $this->tempUploadGuard ??= new class () {
                    /** @var list<string> */
                    public array $files = [];
                    public function __destruct()
                    {
                        foreach ($this->files as $tmpFile) {
                            if (is_file($tmpFile)) {
                                unlink($tmpFile);
                            }
                        }
                    }
                };
                $this->tempUploadGuard->files[] = $tmpPath;
                $fileInfo = [
                    'name'     => $fileName,
                    'tmp_name' => $tmpPath,
                    'size'     => strlen($body),
                    'error'    => UPLOAD_ERR_OK,
                    'type'     => $partHeaders['content-type'] ?? 'application/octet-stream',
                ];
                if (str_ends_with($fieldName, '[]')) {
                    $base = substr($fieldName, 0, -2);
                    $this->cachedFiles[$base][] = $fileInfo;
                } else {
                    $this->cachedFiles[$fieldName] = $fileInfo;
                }
            } else {
                if (str_ends_with($fieldName, '[]')) {
                    $base = substr($fieldName, 0, -2);
                    $this->cachedPost[$base][] = $body;
                } else {
                    $this->cachedPost[$fieldName] = $body;
                }
            }
        }
    }

    /** @return array<string, string> */
    private function parseServerCookies(): array
    {
        if ($this->cachedCookies !== null) {
            return $this->cachedCookies;
        }
        $this->cachedCookies = [];
        foreach ($this->request->headerValues('cookie') as $header) {
            foreach (explode(';', $header) as $pair) {
                $eq = strpos($pair, '=');
                if ($eq === false) {
                    continue;
                }
                $k = trim(substr($pair, 0, $eq));
                $v = urldecode(trim(substr($pair, $eq + 1)));
                if ($k !== '') {
                    $this->cachedCookies[$k] = $v;
                }
            }
        }
        return $this->cachedCookies;
    }

    private static function extractPeerIp(string $remoteAddress): string
    {
        if ($remoteAddress === '') {
            return '';
        }
        if (str_starts_with($remoteAddress, '[')) {
            $end = strpos($remoteAddress, ']');
            return $end !== false ? substr($remoteAddress, 1, $end - 1) : $remoteAddress;
        }
        $colon = strrpos($remoteAddress, ':');
        return $colon !== false ? substr($remoteAddress, 0, $colon) : $remoteAddress;
    }
}
