<?php

declare(strict_types=1);

namespace OmniPHP\Http;

/**
 * 原生纯 PHP HTTP 响应值对象（零外部依赖）。
 *
 * 用于路由 Handler / Middleware / ExceptionHandler 返回状态码、响应头、响应体或文件路径，
 * 由 `FiberKernel` 统一写入 `Owner888\Server\Http\ResponseWriter`。
 */
class Response
{
    /** @var array<string, string|list<string>> */
    protected array $headers = [];

    /** @var ?array{file: string, offset: int, length: int} */
    public ?array $file = null;

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        protected int $status = 200,
        array $headers = [],
        protected string $body = '',
    ) {
        foreach ($headers as $name => $value) {
            $this->headers[(string) $name] = is_array($value)
                ? array_values(array_map(static fn (mixed $v): string => (string) $v, $value))
                : (string) $value;
        }
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function rawStatusCode(): int
    {
        return $this->status;
    }

    public function withStatus(int $code, ?string $reasonPhrase = null): static
    {
        $this->status = $code;
        return $this;
    }

    /**
     * @param string|list<string> $value
     */
    public function header(string $name, string|array $value): static
    {
        return $this->withHeader($name, $value);
    }

    /**
     * @param string|list<string> $value
     */
    public function withHeader(string $name, string|array $value): static
    {
        $key = $this->findHeaderKey($name) ?? $name;
        $this->headers[$key] = is_array($value)
            ? array_values(array_map(static fn (mixed $v): string => (string) $v, $value))
            : (string) $value;
        return $this;
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function withHeaders(array $headers): static
    {
        foreach ($headers as $name => $value) {
            $this->withHeader((string) $name, $value);
        }
        return $this;
    }

    public function withoutHeader(string $name): static
    {
        $key = $this->findHeaderKey($name);
        if ($key !== null) {
            unset($this->headers[$key]);
        }
        return $this;
    }

    /**
     * @return array<string, string|list<string>>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * @return string|list<string>|null
     */
    public function getHeader(string $name): string|array|null
    {
        $key = $this->findHeaderKey($name);
        return $key !== null ? $this->headers[$key] : null;
    }

    public function rawBody(): string
    {
        return $this->body;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function withBody(string $body): static
    {
        $this->body = $body;
        return $this;
    }

    public function withFile(string $file, int $offset = 0, int $length = 0): static
    {
        $this->file = [
            'file'   => $file,
            'offset' => $offset,
            'length' => $length,
        ];
        return $this;
    }

    public function cookie(
        string $name,
        string $value = '',
        ?int $maxAge = null,
        string $path = '',
        string $domain = '',
        bool $secure = false,
        bool $httpOnly = false,
        string $sameSite = '',
    ): static {
        $cookie = $name . '=' . rawurlencode($value);
        if ($maxAge !== null) {
            $cookie .= '; Max-Age=' . $maxAge;
        }
        if ($path !== '') {
            $cookie .= '; Path=' . $path;
        }
        if ($domain !== '') {
            $cookie .= '; Domain=' . $domain;
        }
        if ($secure) {
            $cookie .= '; Secure';
        }
        if ($httpOnly) {
            $cookie .= '; HttpOnly';
        }
        if ($sameSite !== '') {
            $cookie .= '; SameSite=' . $sameSite;
        }

        $key = $this->findHeaderKey('Set-Cookie') ?? 'Set-Cookie';
        if (!isset($this->headers[$key])) {
            $this->headers[$key] = [$cookie];
        } elseif (is_array($this->headers[$key])) {
            $this->headers[$key][] = $cookie;
        } else {
            $this->headers[$key] = [$this->headers[$key], $cookie];
        }

        return $this;
    }

    private function findHeaderKey(string $name): ?string
    {
        $lower = strtolower($name);
        foreach ($this->headers as $existing => $_) {
            if (strtolower($existing) === $lower) {
                return $existing;
            }
        }
        return null;
    }
}
