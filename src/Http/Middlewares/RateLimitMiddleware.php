<?php

declare(strict_types=1);

/**
 * 限流中间件
 * 
 * 基于 IP 地址的请求频率限制
 */

namespace OmniPHP\Http\Middlewares;

use OmniPHP\Http\Middleware;
use OmniPHP\Http\Context;
use OmniPHP\Http\Response;
use OmniPHP\Cache\Redis;

class RateLimitMiddleware implements Middleware
{
    private int $maxRequests;
    private int $windowSeconds;
    private string $prefix;
    
    public function __construct(int $maxRequests = 60, int $windowSeconds = 60, string $prefix = 'rate_limit')
    {
        $this->maxRequests = $maxRequests;
        $this->windowSeconds = $windowSeconds;
        $this->prefix = $prefix;
    }
    
    public function handle(Context $ctx, callable $next): mixed
    {
        $ip = $ctx->ip();
        $key = "{$this->prefix}:{$ip}";

        // 生产使用支持 INCREX 的官方 Redis >= 8.8，返回 [新计数, 实际增量]；ENX 仅在新建 key 时设置窗口过期。
        $reply = Redis::rawCommand(
            'INCREX', $key,
            'BYINT', '1',
            'UBOUND', (string) $this->maxRequests,
            'EX', (string) $this->windowSeconds,
            'ENX'
        );
        if (!is_array($reply) || count($reply) < 2) {
            throw new \RuntimeException('Invalid Redis rate-limit response');
        }
        $count = (int) $reply[0];

        // 检查是否超过限制
        if ((int) $reply[1] === 0) {
            $retryAfter = max(1, (int) Redis::ttl($key)); // 剩余窗口，而非整窗
            return $ctx->error(
                "Rate limit exceeded. Try again in {$retryAfter} seconds.",
                429,
                [
                    'limit' => $this->maxRequests,
                    'window' => $this->windowSeconds,
                    'retry_after' => $retryAfter,
                ]
            );
        }

        // 继续处理请求
        $result = $next($ctx);
        
        // 添加限流头信息
        if (is_array($result)) {
            $ctx->send(200, [
                'Content-Type' => 'application/json; charset=utf-8',
                'X-RateLimit-Limit' => (string) $this->maxRequests,
                'X-RateLimit-Remaining' => (string) ($this->maxRequests - $count),
                'X-RateLimit-Reset' => (string) (time() + $this->windowSeconds),
            ], (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return null;
        }

        if ($result instanceof Response) {
            $result->header('X-RateLimit-Limit', (string) $this->maxRequests);
            $result->header('X-RateLimit-Remaining', (string) max(0, $this->maxRequests - $count));
            $result->header('X-RateLimit-Reset', (string) (time() + $this->windowSeconds));
            return $result;
        }
        
        return $result;
    }
}
