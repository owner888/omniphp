<?php

declare(strict_types=1);

namespace OmniPHP\Cache;

use OmniPHP\Http\ClientLoop;
use Owner888\Async\AbortSignal;
use Owner888\Redis\Config as RedisConfig;
use Owner888\Redis\Pipeline;
use Owner888\Redis\RedisClient;

/**
 * phpredis-compatible asynchronous adapter backed by owner888/php-redis.
 *
 * All I/O executes via ClientLoop::run() on the active Workerman/Revolt Fiber scheduler
 * (or php-async's native loop in standalone CLI/Master contexts), eliminating ext-redis
 * blocking calls and C extension requirements while keeping existing call sites working.
 */
class AsyncRedisAdapter
{
    private RedisClient $client;
    private ?string $lastError = null;

    public function __construct(RedisConfig $config)
    {
        $this->client = new RedisClient($config);
    }

    public function client(): RedisClient
    {
        return $this->client;
    }

    public function ping(?string $message = null): string|bool
    {
        return ClientLoop::run(fn (): string => $this->client->ping($message));
    }

    public function get(string $key): string|false
    {
        $val = ClientLoop::run(fn (): ?string => $this->client->get($key));
        return $val ?? false;
    }

    /**
     * Compatible with phpredis:
     *   set($key, $val)
     *   set($key, $val, 60)
     *   set($key, $val, ['NX', 'EX' => 60])
     */
    public function set(string $key, mixed $value, int|array|null $options = null): bool
    {
        $ttlSeconds = null;
        $ttlMs = null;
        $nx = false;
        $xx = false;

        if (is_int($options) && $options > 0) {
            $ttlSeconds = $options;
        } elseif (is_array($options)) {
            foreach ($options as $k => $v) {
                if (is_int($k) && is_string($v)) {
                    $flag = strtoupper($v);
                    if ($flag === 'NX') {
                        $nx = true;
                    } elseif ($flag === 'XX') {
                        $xx = true;
                    }
                } elseif (is_string($k)) {
                    $opt = strtoupper($k);
                    if ($opt === 'EX') {
                        $ttlSeconds = (int) $v;
                    } elseif ($opt === 'PX') {
                        $ttlMs = (int) $v;
                    }
                }
            }
        }

        return ClientLoop::run(fn (): bool => $this->client->set($key, (string) $value, $ttlSeconds, $ttlMs, $nx, $xx));
    }

    public function setex(string $key, int $ttl, mixed $value): bool
    {
        return ClientLoop::run(fn (): bool => $this->client->set($key, (string) $value, ttlSeconds: $ttl));
    }

    /** @param list<string> $keys @return list<string|false> */
    public function mGet(array $keys): array
    {
        $res = ClientLoop::run(fn (): array => $this->client->mGet($keys));
        return array_map(static fn (?string $v): string|false => $v ?? false, $res);
    }

    public function del(string|array ...$keys): int
    {
        $flat = [];
        foreach ($keys as $k) {
            if (is_array($k)) {
                foreach ($k as $item) {
                    $flat[] = (string) $item;
                }
            } else {
                $flat[] = $k;
            }
        }
        return $flat === [] ? 0 : ClientLoop::run(fn (): int => $this->client->del(...$flat));
    }

    public function delete(string|array ...$keys): int
    {
        return $this->del(...$keys);
    }

    public function exists(string ...$keys): int
    {
        return ClientLoop::run(fn (): int => $this->client->exists(...$keys));
    }

    public function expire(string $key, int $seconds): bool
    {
        return ClientLoop::run(fn (): bool => $this->client->expire($key, $seconds));
    }

    public function pExpire(string $key, int $milliseconds): bool
    {
        return ClientLoop::run(fn (): bool => $this->client->pExpire($key, $milliseconds));
    }

    public function ttl(string $key): int
    {
        return ClientLoop::run(fn (): int => $this->client->ttl($key));
    }

    public function pTtl(string $key): int
    {
        return ClientLoop::run(fn (): int => $this->client->pTtl($key));
    }

    public function incr(string $key): int
    {
        return ClientLoop::run(fn (): int => $this->client->incr($key));
    }

    public function incrBy(string $key, int $by): int
    {
        return ClientLoop::run(fn (): int => $this->client->incrBy($key, $by));
    }

    public function decr(string $key): int
    {
        return ClientLoop::run(fn (): int => $this->client->decr($key));
    }

    public function decrBy(string $key, int $by): int
    {
        return ClientLoop::run(fn (): int => $this->client->decrBy($key, $by));
    }

    /** @return list<string> */
    public function keys(string $pattern): array
    {
        return ClientLoop::run(fn (): array => $this->client->keys($pattern));
    }

    public function flushDB(bool $async = false): bool
    {
        return ClientLoop::run(fn (): bool => $this->client->flushDb($async));
    }

    /** @return array<string, string> */
    public function info(?string $section = null): array
    {
        $raw = (string) ClientLoop::run(fn (): mixed => $section === null
            ? $this->client->command('INFO')
            : $this->client->command('INFO', $section));

        $result = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $result[substr($line, 0, $pos)] = substr($line, $pos + 1);
            }
        }
        return $result;
    }

    // ==================== Lists / Sets / Hashes / ZSets ====================

    public function lPush(string $key, mixed ...$values): int
    {
        return ClientLoop::run(fn (): int => $this->client->lPush($key, ...array_map(strval(...), $values)));
    }

    public function rPush(string $key, mixed ...$values): int
    {
        return ClientLoop::run(fn (): int => $this->client->rPush($key, ...array_map(strval(...), $values)));
    }

    public function lPop(string $key): string|false
    {
        return ClientLoop::run(fn (): ?string => $this->client->lPop($key)) ?? false;
    }

    public function rPop(string $key): string|false
    {
        return ClientLoop::run(fn (): ?string => $this->client->rPop($key)) ?? false;
    }

    public function lLen(string $key): int
    {
        return ClientLoop::run(fn (): int => $this->client->lLen($key));
    }

    /** @return list<string> */
    public function lRange(string $key, int $start, int $stop): array
    {
        return ClientLoop::run(fn (): array => $this->client->lRange($key, $start, $stop));
    }

    public function lTrim(string $key, int $start, int $stop): bool
    {
        $res = ClientLoop::run(fn (): mixed => $this->client->command('LTRIM', $key, $start, $stop));
        return $res === true || $res === 'OK';
    }

    public function hGet(string $key, string $field): string|false
    {
        return ClientLoop::run(fn (): ?string => $this->client->hGet($key, $field)) ?? false;
    }

    public function hSet(string $key, string $field, mixed $value): int
    {
        return ClientLoop::run(fn (): int => $this->client->hSet($key, $field, (string) $value));
    }

    public function hExists(string $key, string $field): bool
    {
        return (bool) ClientLoop::run(fn (): mixed => $this->client->command('HEXISTS', $key, $field));
    }

    public function hIncrBy(string $key, string $field, int $value): int
    {
        return (int) ClientLoop::run(fn (): mixed => $this->client->command('HINCRBY', $key, $field, $value));
    }

    /** @return array<string, string> */
    public function hGetAll(string $key): array
    {
        return ClientLoop::run(fn (): array => $this->client->hGetAll($key));
    }

    public function hDel(string $key, string ...$fields): int
    {
        return ClientLoop::run(fn (): int => $this->client->hDel($key, ...$fields));
    }

    public function zAdd(string $key, float $score, string $member): int
    {
        return ClientLoop::run(fn (): int => $this->client->zAdd($key, $score, $member));
    }

    public function zRem(string $key, string ...$members): int
    {
        return ClientLoop::run(fn (): int => $this->client->zRem($key, ...$members));
    }

    /** @return list<string> */
    public function zRangeByScore(string $key, string|float|int $min, string|float|int $max, array $options = []): array
    {
        $limit = null;
        $offset = 0;
        if (isset($options['limit']) && is_array($options['limit']) && count($options['limit']) >= 2) {
            $offset = (int) $options['limit'][0];
            $limit = (int) $options['limit'][1];
        }
        return ClientLoop::run(fn (): array => $this->client->zRangeByScore($key, (string) $min, (string) $max, $limit, $offset));
    }

    public function zCard(string $key): int
    {
        return ClientLoop::run(fn (): int => $this->client->zCard($key));
    }

    // ==================== Streams ====================

    public function xAdd(string $stream, string $id, array $fields, int $maxLen = 0, bool $approximate = false): string
    {
        return ClientLoop::run(fn (): string => $this->client->xAdd(
            $stream,
            $fields,
            $id,
            $maxLen > 0 ? $maxLen : null,
            $approximate,
        ));
    }

    public function xGroup(string $operation, string $stream, string $group, mixed ...$args): mixed
    {
        $op = strtoupper($operation);
        if ($op === 'CREATE') {
            $id = (string) ($args[0] ?? '$');
            $mkStream = (bool) ($args[1] ?? false);
            return ClientLoop::run(fn (): bool => $this->client->xGroupCreate($stream, $group, $id, $mkStream));
        }

        return ClientLoop::run(fn (): mixed => $this->client->command('XGROUP', $op, $stream, $group, ...array_map(strval(...), $args)));
    }

    /**
     * @param array<string, string> $streams
     * @return array<string, array<string, array<string, string>>>
     */
    public function xReadGroup(
        string $group,
        string $consumer,
        array $streams,
        ?int $count = null,
        ?int $blockMs = null,
        ?AbortSignal $signal = null,
    ): array {
        return ClientLoop::run(fn (): array => $this->client->xReadGroup($group, $consumer, $streams, $count, $blockMs, $signal));
    }

    public function xAck(string $stream, string $group, array $ids): int
    {
        return ClientLoop::run(fn (): int => $this->client->xAck($stream, $group, ...array_map(strval(...), $ids)));
    }

    public function xLen(string $stream): int
    {
        return ClientLoop::run(fn (): int => $this->client->xLen($stream));
    }

    /** @return array<string, array<string, string>> */
    public function xRange(string $stream, string $start = '-', string $end = '+', int $count = -1): array
    {
        return ClientLoop::run(fn (): array => $this->client->xRange($stream, $start, $end, $count > 0 ? $count : null));
    }

    /** @return array<string, array<string, string>> */
    public function xRevRange(string $stream, string $end = '+', string $start = '-', int $count = -1): array
    {
        return ClientLoop::run(fn (): array => $this->client->xRevRange($stream, $end, $start, $count > 0 ? $count : null));
    }

    public function xDel(string $stream, array $ids): int
    {
        return ClientLoop::run(fn (): int => $this->client->xDel($stream, ...array_map(strval(...), $ids)));
    }

    public function xPending(string $stream, string $group, ?string $start = null, ?string $end = null, ?int $count = null, ?string $consumer = null): mixed
    {
        $args = [$stream, $group];
        if ($start !== null && $end !== null && $count !== null) {
            $args[] = $start;
            $args[] = $end;
            $args[] = $count;
            if ($consumer !== null) {
                $args[] = $consumer;
            }
        }
        return ClientLoop::run(fn (): mixed => $this->client->command('XPENDING', ...$args));
    }

    /** @return array<string, array<string, string>> */
    public function xClaim(string $stream, string $group, string $consumer, int $minIdleMs, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $reply = ClientLoop::run(fn (): mixed => $this->client->command('XCLAIM', $stream, $group, $consumer, $minIdleMs, ...array_map(strval(...), $ids)));
        return is_array($reply) ? self::decodeEntries($reply) : [];
    }

    /** @return array{0: string, 1: array<string, array<string, string>>, 2?: array<int, string>} */
    public function xAutoClaim(string $stream, string $group, string $consumer, int $minIdleMs, string $start = '0-0', int $count = -1): array
    {
        $args = [$stream, $group, $consumer, $minIdleMs, $start];
        if ($count > 0) {
            $args[] = 'COUNT';
            $args[] = $count;
        }
        $reply = ClientLoop::run(fn (): mixed => $this->client->command('XAUTOCLAIM', ...$args));
        if (!is_array($reply) || count($reply) < 2) {
            return ['0-0', []];
        }
        return [
            (string) $reply[0],
            is_array($reply[1]) ? self::decodeEntries($reply[1]) : [],
            is_array($reply[2] ?? null) ? $reply[2] : [],
        ];
    }

    public function xInfo(string $operation, string $stream, ?string $group = null): mixed
    {
        $args = [strtoupper($operation), $stream];
        if ($group !== null) {
            $args[] = $group;
        }
        $reply = ClientLoop::run(fn (): mixed => $this->client->command('XINFO', ...$args));
        if (!is_array($reply)) {
            return [];
        }
        if (in_array(strtoupper($operation), ['CONSUMERS', 'GROUPS'], true)) {
            $rows = [];
            foreach ($reply as $row) {
                if (is_array($row)) {
                    $rows[] = self::pairsToMap($row);
                }
            }
            return $rows;
        }
        return self::pairsToMap($reply);
    }

    public function publish(string $channel, string $message): int
    {
        return (int) ClientLoop::run(fn (): mixed => $this->client->command('PUBLISH', $channel, $message));
    }

    /**
     * Compatible with phpredis `$redis->eval($script, $args, $numKeys)`.
     *
     * @param array<int|string, mixed> $args
     */
    public function eval(string $script, array $args = [], int $numKeys = 0): mixed
    {
        $flat = array_values(array_map(
            static fn (mixed $a): string|int|float|bool => is_scalar($a) ? $a : (string) $a,
            $args,
        ));
        return ClientLoop::run(fn (): mixed => $this->client->command('EVAL', $script, $numKeys, ...$flat));
    }

    /**
     * Compatible with phpredis `$redis->evalSha($sha1, $args, $numKeys)`.
     *
     * @param array<int|string, mixed> $args
     */
    public function evalSha(string $sha1, array $args = [], int $numKeys = 0): mixed
    {
        $flat = array_values(array_map(
            static fn (mixed $a): string|int|float|bool => is_scalar($a) ? $a : (string) $a,
            $args,
        ));
        return ClientLoop::run(fn (): mixed => $this->client->command('EVALSHA', $sha1, $numKeys, ...$flat));
    }

    // ==================== Raw / Pipeline / Multi ====================

    public function rawCommand(string $command, mixed ...$args): mixed
    {
        return ClientLoop::run(fn (): mixed => $this->client->command($command, ...array_map(
            static fn (mixed $a): string|int|float|bool => is_scalar($a) ? $a : (string) $a,
            $args,
        )));
    }

    /**
     * Compatible with phpredis `$redis->multi(\Redis::PIPELINE)->setex(...)->exec()`.
     * Mode 2 = PIPELINE (matches \Redis::PIPELINE), Mode 1 = MULTI/EXEC transaction.
     */
    public function multi(int $mode = 1): object
    {
        $isPipeline = $mode === 2;
        $client = $this->client;

        return new class($client, $isPipeline) {
            /** @var list<array{0: string, 1: list<mixed>}> */
            private array $queued = [];

            public function __construct(
                private readonly RedisClient $client,
                private readonly bool $isPipeline,
            ) {
            }

            public function setex(string $key, int $ttl, mixed $value): self
            {
                $this->queued[] = ['SET', [$key, (string) $value, 'EX', $ttl]];
                return $this;
            }

            public function set(string $key, mixed $value): self
            {
                $this->queued[] = ['SET', [$key, (string) $value]];
                return $this;
            }

            public function del(string ...$keys): self
            {
                $this->queued[] = ['DEL', $keys];
                return $this;
            }

            public function __call(string $name, array $arguments): self
            {
                $this->queued[] = [strtoupper($name), $arguments];
                return $this;
            }

            /** @return array<int, mixed>|false */
            public function exec(): array|false
            {
                $queued = $this->queued;
                $this->queued = [];
                $build = static function (Pipeline $p) use ($queued): void {
                    foreach ($queued as [$cmd, $args]) {
                        $p->command($cmd, ...array_map(
                            static fn (mixed $a): string|int|float|bool => is_scalar($a) ? $a : (string) $a,
                            $args,
                        ));
                    }
                };

                $res = ClientLoop::run(fn (): ?array => $this->isPipeline
                    ? $this->client->pipeline($build)
                    : $this->client->transaction($build));

                return $res ?? false;
            }
        };
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function clearLastError(): bool
    {
        $this->lastError = null;
        return true;
    }

    public function close(): void
    {
        $this->client->close();
    }

    /** Fallback proxy for any other Redis command. */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->rawCommand(strtoupper($method), ...$arguments);
    }

    /** @param array<int, mixed> $entries @return array<string, array<string, string>> */
    private static function decodeEntries(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || count($entry) < 2) {
                continue;
            }
            $id = (string) $entry[0];
            $out[$id] = is_array($entry[1]) ? self::pairsToMap($entry[1]) : [];
        }
        return $out;
    }

    /** @param array<int, mixed> $flat @return array<string, mixed> */
    private static function pairsToMap(array $flat): array
    {
        $map = [];
        $count = count($flat);
        for ($i = 0; $i + 1 < $count; $i += 2) {
            $map[(string) $flat[$i]] = $flat[$i + 1];
        }
        return $map;
    }
}
