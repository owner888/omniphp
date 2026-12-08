<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Cache;

use OmniPHP\Cache\AsyncRedisAdapter;
use OmniPHP\Queue\HandlerInterface;
use Owner888\Async\AbortSignal;
use Owner888\Async\Async;
use Owner888\Redis\Config as RedisConfig;
use Owner888\Server\Connection;
use Owner888\Server\ServerConfig;
use Owner888\Server\TcpServer;
use PHPUnit\Framework\TestCase;

final class AsyncRedisAdapterTest extends TestCase
{
    public function testHandlerInterfaceAutoloadsDirectlyViaPsr4(): void
    {
        self::assertTrue(interface_exists(HandlerInterface::class));
    }

    public function testEvalAndPhpredisCompatCommandsEncodeWireProtocolProperly(): void
    {
        /** @var list<list<string>> $received */
        $received = [];

        Async::run(function () use (&$received): void {
            $server = new TcpServer(
                static function (Connection $conn, AbortSignal $stop) use (&$received): void {
                    while ($conn->isOpen() && !$stop->aborted()) {
                        $line = $conn->readUntil("\r\n", 2048, 2.0, $stop);
                        if ($line === null || !str_starts_with($line, '*')) {
                            break;
                        }
                        $count = (int) substr($line, 1);
                        $cmd = [];
                        for ($i = 0; $i < $count; $i++) {
                            $lenLine = $conn->readUntil("\r\n", 2048, 2.0, $stop);
                            if ($lenLine === null || !str_starts_with($lenLine, '$')) {
                                break 2;
                            }
                            $len = (int) substr($lenLine, 1);
                            $arg = $conn->readExact($len, 2.0, $stop);
                            $conn->readExact(2, 2.0, $stop); // trailing CRLF
                            $cmd[] = $arg;
                        }
                        $received[] = $cmd;
                        $op = strtoupper($cmd[0] ?? '');
                        $reply = match ($op) {
                            'EVAL'    => "\$10\r\n{\"ok\":123}\r\n",
                            'EVALSHA' => ":42\r\n",
                            'LTRIM'   => "+OK\r\n",
                            'HEXISTS' => ":1\r\n",
                            'HINCRBY'   => ":7\r\n",
                            'PUBLISH'   => ":2\r\n",
                            'XREVRANGE' => "*1\r\n*2\r\n\$3\r\n2-0\r\n*2\r\n\$3\r\njob\r\n\$4\r\nmail\r\n",
                            default     => "+OK\r\n",
                        };
                        $conn->write($reply, 2.0, $stop);
                    }
                },
                new ServerConfig(host: '127.0.0.1', port: 0, drainTimeout: 1.0),
            );
            $server->listen();
            $serverFiber = Async::spawn(static fn () => $server->serve());

            try {
                $adapter = new AsyncRedisAdapter(new RedisConfig(
                    host: '127.0.0.1',
                    port: $server->port(),
                    poolSize: 1,
                ));

                $script = "return redis.call('GET', KEYS[1])";
                self::assertSame('{"ok":123}', $adapter->eval($script, ['my:key', 'arg1'], 1));
                self::assertSame(42, $adapter->evalSha('deadbeef', ['k1'], 1));
                self::assertTrue($adapter->lTrim('mylist', 0, 50));
                self::assertTrue($adapter->hExists('online', 'u1'));
                self::assertSame(7, $adapter->hIncrBy('counts', 'u1', 3));
                self::assertSame(2, $adapter->publish('events', 'hello'));
                self::assertSame(['2-0' => ['job' => 'mail']], $adapter->xRevRange('stream:failed', '+', '-', 30));

                $adapter->close();
            } finally {
                $server->stop();
                $serverFiber->await();
            }
        });

        self::assertCount(7, $received);
        self::assertSame(['EVAL', "return redis.call('GET', KEYS[1])", '1', 'my:key', 'arg1'], $received[0]);
        self::assertSame(['EVALSHA', 'deadbeef', '1', 'k1'], $received[1]);
        self::assertSame(['LTRIM', 'mylist', '0', '50'], $received[2]);
        self::assertSame(['HEXISTS', 'online', 'u1'], $received[3]);
        self::assertSame(['HINCRBY', 'counts', 'u1', '3'], $received[4]);
        self::assertSame(['PUBLISH', 'events', 'hello'], $received[5]);
        self::assertSame(['XREVRANGE', 'stream:failed', '+', '-', 'COUNT', '30'], $received[6]);
    }

    public function testContextPostParsesJsonBody(): void
    {
        $req = \OmniPHP\Http\Context::createRequest(
            method: 'POST',
            path: '/api/test',
            headers: ['Content-Type' => 'application/json; charset=utf-8'],
            body: '{"user_id":42,"payload":{"text":"hello"}}',
        );
        $ctx = new \OmniPHP\Http\Context(\OmniPHP\Http\Context::createMemoryWriter(), $req);
        self::assertSame(42, $ctx->post('user_id'));
        self::assertSame(['text' => 'hello'], $ctx->post('payload'));
        self::assertSame(['user_id' => 42, 'payload' => ['text' => 'hello']], $ctx->post());
    }
}
