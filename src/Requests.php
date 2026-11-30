<?php

declare(strict_types=1);

namespace OmniPHP;

use OmniPHP\Http\ClientLoop;
use Owner888\Async\AbortController;
use Owner888\Async\Loop;
use Owner888\Http\HttpClient;
use Owner888\Http\Request;
use Owner888\Http\Response as HttpResponse;
use Throwable;

/**
 * Requests - 简洁的 HTTP 客户端
 * 
 * 类似 Python requests 库的 PHP 实现
 * 
 * @example
 * $response = Requests::get('https://api.example.com/data');
 * $response = Requests::post('https://api.example.com/submit', ['json' => ['key' => 'value']]);
 * $response = Requests::put('https://api.example.com/update', ['data' => ['key' => 'value']]);
 * $response = Requests::delete('https://api.example.com/delete');
 */
class Requests
{
    // 默认配置
    private static array $defaultConfig = [
        'timeout' => 30,
        'connect_timeout' => 10,
        'user_agent' => 'PHP-Requests/1.0',
        'verify_ssl' => true,
        'follow_redirects' => true,
        'max_redirects' => 5,
        'headers' => [],
        'cookies' => null,
    ];

    private const int MAX_HISTORY = 50;

    private array $config;
    private array $history = [];

    /**
     * 构造函数
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge(self::$defaultConfig, $config);
    }

    /**
     * 创建 Requests 实例的快捷方法
     */
    public static function create(array $config = []): self
    {
        return new self($config);
    }

    /**
     * 设置全局默认配置
     */
    public static function setDefaultConfig(array $config): void
    {
        self::$defaultConfig = array_merge(self::$defaultConfig, $config);
    }

    // ==================== HTTP Methods ====================

    /**
     * GET 请求
     */
    public static function get(string $url, array $options = []): Response
    {
        return self::create()->_request('GET', $url, $options);
    }

    /**
     * POST 请求
     */
    public static function post(string $url, array $options = []): Response
    {
        return self::create()->_request('POST', $url, $options);
    }

    /**
     * PUT 请求
     */
    public static function put(string $url, array $options = []): Response
    {
        return self::create()->_request('PUT', $url, $options);
    }

    /**
     * PATCH 请求
     */
    public static function patch(string $url, array $options = []): Response
    {
        return self::create()->_request('PATCH', $url, $options);
    }

    /**
     * DELETE 请求
     */
    public static function delete(string $url, array $options = []): Response
    {
        return self::create()->_request('DELETE', $url, $options);
    }

    /**
     * HEAD 请求
     */
    public static function head(string $url, array $options = []): Response
    {
        return self::create()->_request('HEAD', $url, $options);
    }

    /**
     * OPTIONS 请求
     */
    public static function options(string $url, array $options = []): Response
    {
        return self::create()->_request('OPTIONS', $url, $options);
    }

    // ==================== Instance Methods ====================

    /**
     * 发送请求
     */
    public function request(string $method, string $url, array $options = []): Response
    {
        return $this->_request($method, $url, $options);
    }

    /**
     * 获取请求历史
     */
    public function getHistory(): array
    {
        return $this->history;
    }

    /**
     * 清空请求历史
     */
    public function clearHistory(): void
    {
        $this->history = [];
    }

    // ==================== Private Methods ====================

    /**
     * 内部请求处理
     */
    private function _request(string $method, string $url, array $options): Response
    {
        $options = $this->parseOptions($options);
        
        try {
            $request = $this->buildRequest($method, $url, $options);
            $response = ClientLoop::run(fn (): Response => $this->send($request, $options));
        } catch (Throwable $error) {
            $response = new Response(0, '', [], $error->getMessage());
        }
        
        $this->history[] = [
            'method' => $method,
            'url' => $url,
            'status_code' => $response->statusCode,
            'response' => $response,
        ];
        if (count($this->history) > self::MAX_HISTORY) {
            array_shift($this->history);
        }
        
        return $response;
    }

    /**
     * 解析选项
     */
    private function parseOptions(array $options): array
    {
        return [
            'params' => $options['params'] ?? [],
            'data' => $options['data'] ?? null,
            'json' => $options['json'] ?? null,
            'files' => $options['files'] ?? [],
            'headers' => array_merge($this->config['headers'], $options['headers'] ?? []),
            'cookies' => $options['cookies'] ?? $this->config['cookies'],
            'timeout' => $options['timeout'] ?? $this->config['timeout'],
            'connect_timeout' => $options['connect_timeout'] ?? $this->config['connect_timeout'],
            'user_agent' => $options['user_agent'] ?? $this->config['user_agent'],
            'verify_ssl' => $options['verify_ssl'] ?? $this->config['verify_ssl'],
            'follow_redirects' => $options['follow_redirects'] ?? $this->config['follow_redirects'],
            'max_redirects' => $options['max_redirects'] ?? $this->config['max_redirects'],
            'auth' => $options['auth'] ?? null,
        ];
    }

    private function buildRequest(string $method, string $url, array $options): Request
    {
        if (!$options['verify_ssl']) {
            throw new \InvalidArgumentException('Unverified TLS is not supported by php-http');
        }
        $url = explode('#', $url, 2)[0];
        if ($options['params'] !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($options['params']);
        }
        $headers = array_change_key_case($options['headers'], CASE_LOWER);
        $headers['user-agent'] ??= $options['user_agent'];
        if ($options['auth'] !== null) {
            $headers['authorization'] ??= 'Basic ' . base64_encode(is_array($options['auth']) ? implode(':', $options['auth']) : $options['auth']);
        }
        if ($options['cookies'] !== null) {
            $headers['cookie'] ??= is_array($options['cookies'])
                ? http_build_query($options['cookies'], '', '; ', PHP_QUERY_RFC3986)
                : $options['cookies'];
        }

        $body = null;
        $method = strtoupper($method);
        if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            if ($options['json'] !== null) {
                $body = json_encode($options['json'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $headers['content-type'] ??= 'application/json';
            } elseif ($options['data'] !== null) {
                $body = is_array($options['data']) ? http_build_query($options['data']) : (string)$options['data'];
                $headers['content-type'] ??= 'application/x-www-form-urlencoded';
            } elseif ($options['files'] !== []) {
                [$body, $headers['content-type']] = $this->multipart($options['files']);
            }
        }
        foreach ($headers as $name => $value) {
            if (preg_match('/[\r\n]/', $name . $value)) {
                throw new \InvalidArgumentException('Invalid HTTP header');
            }
        }
        return new Request($method, $url, $headers, $body);
    }

    private function send(Request $request, array $options): Response
    {
        $timeout = (float)$options['timeout'];
        $client = new HttpClient(timeout: $timeout > 0 ? $timeout : null);
        $controller = new AbortController();
        $loop = Loop::scheduler();
        $timer = $timeout > 0 ? $loop->delay($timeout, fn () => $controller->abort('HTTP request timed out')) : null;
        try {
            for ($hop = 0; ; $hop++) {
                $response = $client->send($request, $controller->signal);
                $consumed = false;
                try {
                    $location = $response->header('location');
                    if (!$options['follow_redirects'] || $location === null || !in_array($response->status, [301, 302, 303, 307, 308], true)) {
                        $body = $response->body->all();
                        $consumed = true;
                        return new Response($response->status, $body, $response->headers);
                    }
                    if ($hop >= (int)$options['max_redirects']) {
                        throw new \RuntimeException('Too many HTTP redirects');
                    }
                    $request = $this->redirect($request, $response, $location);
                } finally {
                    // Fully consumed bodies are already returned to the connection pool.
                    if (!$consumed) {
                        $response->body->close();
                    }
                }
            }
        } finally {
            if ($timer !== null) {
                $loop->cancel($timer);
            }
        }
    }

    private function redirect(Request $request, HttpResponse $response, string $location): Request
    {
        $from = parse_url($request->url);
        $base = $from['scheme'] . '://' . $from['host'] . (isset($from['port']) ? ':' . $from['port'] : '');
        $location = explode('#', trim($location), 2)[0];
        $url = match (true) {
            preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1 => $location,
            str_starts_with($location, '//') => $from['scheme'] . ':' . $location,
            str_starts_with($location, '/') => $base . $location,
            str_starts_with($location, '?') => $base . ($from['path'] ?? '/') . $location,
            $location === '' => $request->url,
            default => $base . rtrim(dirname($from['path'] ?? '/'), '/') . '/' . $location,
        };
        $to = parse_url($url);
        if ($to === false || !isset($to['host']) || !in_array($to['scheme'] ?? '', ['http', 'https'], true) || isset($to['user'])) {
            throw new \RuntimeException('Invalid HTTP redirect URL');
        }
        $headers = $request->headers;
        $origin = static fn (array $parts): array => [$parts['scheme'], strtolower($parts['host']), $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80)];
        $method = $request->method;
        $body = $request->body;
        if (($response->status === 303 && $method !== 'HEAD') || (in_array($response->status, [301, 302], true) && $method === 'POST')) {
            $method = 'GET';
            $body = null;
            unset($headers['content-type'], $headers['content-length']);
        }
        if ($origin($from) !== $origin($to)) {
            if ($body !== null) {
                throw new \RuntimeException('Refusing to forward request body to another origin');
            }
            $headers = array_intersect_key($headers, array_flip(['accept', 'accept-encoding', 'accept-language', 'user-agent']));
        }
        return new Request($method, $url, $headers, $body);
    }

    /** Small local-file uploads only; large files use the application's chunked upload flow. */
    private function multipart(array $files): array
    {
        $boundary = bin2hex(random_bytes(16));
        $body = '';
        $limit = 8 * 1024 * 1024;
        foreach ($files as $key => $file) {
            $path = is_string($file) ? $file : ($file['path'] ?? $file[0] ?? '');
            $name = is_string($file) ? basename($path) : ($file['name'] ?? basename($path));
            $type = is_string($file) ? 'application/octet-stream' : ($file['type'] ?? 'application/octet-stream');
            if (strpbrk((string)$key . $name, "\r\n\"\\") !== false || strpbrk($type, "\r\n") !== false) {
                throw new \InvalidArgumentException('Invalid multipart metadata');
            }
            $path = realpath($path);
            if ($path === false || !is_file($path) || !is_readable($path) || filesize($path) > $limit - strlen($body)) {
                throw new \InvalidArgumentException('Unreadable file or multipart upload exceeds 8 MiB');
            }
            $contents = file_get_contents($path, false, null, 0, $limit + 1);
            if ($contents === false) {
                throw new \RuntimeException('Cannot read upload file');
            }
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"; filename=\"{$name}\"\r\nContent-Type: {$type}\r\n\r\n{$contents}\r\n";
            if (strlen($body) > $limit) {
                throw new \InvalidArgumentException('Multipart upload exceeds 8 MiB');
            }
        }
        return [$body . "--{$boundary}--\r\n", 'multipart/form-data; boundary=' . $boundary];
    }
}

/**
 * HTTP Response 类
 */
class Response
{
    public int $statusCode;
    public string $body;
    public array $headers;
    public ?string $error;
    public ?array $json = null;

    public function __construct(int $statusCode, string $body, array $headers, ?string $error = null)
    {
        $this->statusCode = $statusCode;
        $this->body = $body;
        $this->headers = $headers;
        $this->error = $error;

        // 自动解析 JSON
        if ($this->isJson()) {
            $decoded = json_decode($body, true);
            $this->json = is_array($decoded) ? $decoded : null;
        }
    }

    /**
     * 检查是否为 JSON 响应
     */
    public function isJson(): bool
    {
        $contentType = strtolower($this->getContentType());
        return str_contains($contentType, 'application/json');
    }

    /**
     * 获取内容类型
     */
    public function getContentType(): string
    {
        foreach ($this->headers as $name => $header) {
            if (is_string($name) && strcasecmp($name, 'Content-Type') === 0) {
                return $header;
            }
            if (is_int($name) && stripos($header, 'Content-Type:') === 0) {
                return trim(substr($header, strlen('Content-Type:')));
            }
        }
        return '';
    }

    /**
     * 获取响应文本
     */
    public function text(): string
    {
        return $this->body;
    }

    /**
     * 获取 JSON 数据
     */
    public function json(): ?array
    {
        return $this->json;
    }

    /**
     * 检查是否成功 (2xx 状态码)
     */
    public function ok(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }

    /**
     * 检查是否为重定向
     */
    public function isRedirect(): bool
    {
        return in_array($this->statusCode, [301, 302, 303, 307, 308]);
    }

    /**
     * 检查是否有错误
     */
    public function hasError(): bool
    {
        return $this->error !== null || $this->statusCode >= 400;
    }

    /**
     * 获取状态码描述
     */
    public function getStatusReason(): string
    {
        $reasons = [
            200 => 'OK',
            201 => 'Created',
            204 => 'No Content',
            301 => 'Moved Permanently',
            302 => 'Found',
            304 => 'Not Modified',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            500 => 'Internal Server Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
        ];
        return $reasons[$this->statusCode] ?? 'Unknown';
    }

    /**
     * 转换为字符串
     */
    public function __toString(): string
    {
        return $this->body;
    }
}

/**
 * 请求异常类
 */
class RequestsException extends \Exception
{
    public ?Response $response;

    public function __construct(string $message, ?Response $response = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->response = $response;
    }
}
