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

        // Lua 单次原子执行固定窗口限流，兼容 Ubuntu 官方 Redis 8.0 及更早支持 EVAL 的版本。
        // 不使用 Redis 8.8 才有的 INCREX，也不退化成非原子的 GET/SET。
        // 仅新建 key（或修复无 TTL 的旧 key）时设置过期；已达上限不再增加计数。
        $reply = Redis::eval(<<<'LUA'
local raw = redis.call('GET', KEYS[1])
local count = tonumber(raw or '0')
if count == nil then return redis.error_reply('invalid rate-limit counter') end
local limit = tonumber(ARGV[1])
local window = tonumber(ARGV[2])
if count >= limit then
    local ttl = redis.call('TTL', KEYS[1])
    if ttl < 0 then
        redis.call('EXPIRE', KEYS[1], window)
        ttl = window
    end
    return {count, 0, ttl}
end
count = redis.call('INCR', KEYS[1])
if not raw or redis.call('TTL', KEYS[1]) < 0 then
    redis.call('EXPIRE', KEYS[1], window)
end
return {count, 1, redis.call('TTL', KEYS[1])}
LUA, [$key, $this->maxRequests, $this->windowSeconds], 1);
        if (!is_array($reply) || count($reply) !== 3) {
            throw new \RuntimeException('Invalid Redis rate-limit response');
        }
        $count = (int) $reply[0];
        $retryAfter = max(1, (int) $reply[2]);

        // 检查是否超过限制
        if ((int) $reply[1] === 0) {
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
                'X-RateLimit-Reset' => (string) (time() + $retryAfter),
            ], (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return null;
        }

        if ($result instanceof Response) {
            $result->header('X-RateLimit-Limit', (string) $this->maxRequests);
            $result->header('X-RateLimit-Remaining', (string) max(0, $this->maxRequests - $count));
            $result->header('X-RateLimit-Reset', (string) (time() + $retryAfter));
            return $result;
        }
        
        return $result;
    }
}
