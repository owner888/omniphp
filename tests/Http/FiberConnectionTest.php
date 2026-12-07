<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Http;

use OmniPHP\Http\FiberConnection;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use Owner888\Async\Socket;
use Owner888\Server\Http\HttpServer;
use Owner888\Server\Http\Request as ServerRequest;
use Owner888\Server\Http\ResponseWriter;
use Owner888\Server\ServerConfig;
use PHPUnit\Framework\TestCase;
use Workerman\Protocols\Http\Chunk;
use Workerman\Protocols\Http\Response;
use Workerman\Protocols\Http\ServerSentEvents;

final class FiberConnectionTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        Loop::reset();
        $this->tempDir = sys_get_temp_dir() . '/omniphp_fiber_conn_' . uniqid('', true);
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir . '/*') ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
        Loop::reset();
    }

    public function testAdaptsResponseChunkSseAndWithFileOverRealTcp(): void
    {
        $filePath = $this->tempDir . '/hello.txt';
        file_put_contents($filePath, 'fiber-file-body');

        Async::run(function () use ($filePath): void {
            $server = new HttpServer(
                static function (ServerRequest $req, ResponseWriter $writer) use ($filePath): void {
                    $conn = new FiberConnection($req, $writer);
                    try {
                        if ($req->path === '/json') {
                            $conn->send(new Response(201, ['Content-Type' => 'application/json'], '{"ok":true}'));
                            return;
                        }
                        if ($req->path === '/chunked') {
                            $conn->send(new Response(200, ['Content-Type' => 'text/plain', 'Transfer-Encoding' => 'chunked'], ''));
                            $conn->send(new Chunk('hello '));
                            $conn->send(new Chunk('chunk'));
                            $conn->send(new Chunk(''));
                            return;
                        }
                        if ($req->path === '/sse') {
                            $conn->send(new Response(200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache'], ''));
                            $conn->send(new ServerSentEvents(['event' => 'tip', 'data' => 'hi']));
                            $conn->close();
                            return;
                        }
                        if ($req->path === '/file') {
                            $conn->send(new Response(200)->withFile($filePath));
                            return;
                        }
                        $conn->send(new Response(200, ['Content-Type' => 'text/plain'], $conn->getRemoteIp()));
                    } finally {
                        $conn->detach();
                    }
                },
                new ServerConfig(host: '127.0.0.1', port: 0, drainTimeout: 2.0),
            );
            $server->listen();
            $port = $server->port();
            $serveFuture = Async::spawn(static fn () => $server->serve());

            try {
                $fetch = static function (string $path) use ($port): string {
                    $s = Socket::connect('127.0.0.1', $port);
                    try {
                        $s->write("GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                        $raw = '';
                        while (($chunk = $s->read(8192, 5.0)) !== null && $chunk !== '') {
                            $raw .= $chunk;
                        }
                        return $raw;
                    } finally {
                        $s->close();
                    }
                };

                $r1 = $fetch('/json');
                self::assertStringContainsString('HTTP/1.1 201 Created', $r1);
                self::assertStringEndsWith('{"ok":true}', $r1);

                $r2 = $fetch('/chunked');
                self::assertStringContainsString('Transfer-Encoding: chunked', $r2);
                self::assertStringContainsString("6\r\nhello \r\n5\r\nchunk\r\n0\r\n\r\n", $r2);

                $r3 = $fetch('/sse');
                self::assertStringContainsString('Content-Type: text/event-stream', $r3);
                self::assertStringContainsString('X-Accel-Buffering: no', $r3);
                self::assertStringContainsString("event: tip\ndata: hi\n\n", $r3);

                $r4 = $fetch('/file');
                self::assertStringContainsString('Content-Length: 15', $r4);
                self::assertStringEndsWith('fiber-file-body', $r4);

                $r5 = $fetch('/ip');
                self::assertStringEndsWith('127.0.0.1', $r5);
            } finally {
                $server->stop();
                $serveFuture->await();
            }
        });
    }
}
