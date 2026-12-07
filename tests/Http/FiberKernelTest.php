<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Http;

use Generator;
use OmniPHP\Http\Context;
use OmniPHP\Http\FiberKernel;
use OmniPHP\Http\Middlewares\CorsMiddleware;
use OmniPHP\Http\Middlewares\ResponseMiddleware;
use OmniPHP\Http\Router;
use OmniPHP\Http\StreamedResponse;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use Owner888\Async\Socket;
use Owner888\Server\Http\HttpServer;
use Owner888\Server\ServerConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FiberKernelTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        Loop::reset();
        Router::clear();
        $this->tempDir = sys_get_temp_dir() . '/omniphp_fiber_kernel_' . uniqid('', true);
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        Router::clear();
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

    public function testEndToEndRouterMiddlewareStreamFileAndKeepAlive(): void
    {
        $filePath = $this->tempDir . '/doc.txt';
        file_put_contents($filePath, 'omniphp-on-php-server');

        Router::middleware(new CorsMiddleware());
        Router::middleware(new ResponseMiddleware(enabled: true));

        Router::get('/users/{id:int}', static function (Context $ctx): array {
            return [
                'id' => (int) $ctx->param('id'),
                'lang' => $ctx->query('lang', 'en'),
                'nullable' => null, // stripNulls 验证
            ];
        });

        Router::post('/echo', static function (Context $ctx): array {
            return ['payload' => $ctx->jsonBody()];
        });

        Router::get('/stream', static function (Context $ctx): StreamedResponse {
            return new StreamedResponse((static function (): Generator {
                yield 'part-A|';
                yield 'part-B';
            })(), 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        });

        Router::get('/download', static function (Context $ctx) use ($filePath): void {
            $ctx->file($filePath);
        });

        Router::get('/boom', static function (Context $ctx): array {
            throw new RuntimeException('boom inside handler');
        });

        Async::run(static function (): void {
            $server = new HttpServer(
                FiberKernel::handle(...),
                new ServerConfig(host: '127.0.0.1', port: 0, drainTimeout: 2.0),
            );
            $server->listen();
            $port = $server->port();
            $serveFuture = Async::spawn(static fn () => $server->serve());

            try {
                // 1. Keep-Alive 同连接连续发 GET /users/42 + POST /echo
                $s = Socket::connect('127.0.0.1', $port);
                try {
                    $s->write("GET /users/42?lang=zh HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: keep-alive\r\n\r\n");
                    $r1 = self::readRawHttp($s);
                    self::assertStringContainsString('HTTP/1.1 200 OK', $r1['head']);
                    self::assertStringContainsString('Access-Control-Allow-Origin: *', $r1['head']);
                    $j1 = json_decode($r1['body'], true);
                    self::assertTrue($j1['success']);
                    self::assertSame(42, $j1['data']['id']);
                    self::assertSame('zh', $j1['data']['lang']);
                    self::assertArrayNotHasKey('nullable', $j1['data']);

                    $body = '{"msg":"hello"}';
                    $s->write("POST /echo HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n{$body}");
                    $r2 = self::readRawHttp($s);
                    self::assertStringContainsString('HTTP/1.1 200 OK', $r2['head']);
                    $j2 = json_decode($r2['body'], true);
                    self::assertSame(['msg' => 'hello'], $j2['data']['payload']);
                } finally {
                    $s->close();
                }

                // 2. StreamedResponse 透传 + 原生 chunked 流式响应
                $s2 = Socket::connect('127.0.0.1', $port);
                try {
                    $s2->write("GET /stream HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                    $raw = self::readAll($s2);
                    self::assertStringContainsString('Transfer-Encoding: chunked', $raw);
                    self::assertStringContainsString("7\r\npart-A|\r\n6\r\npart-B\r\n0\r\n\r\n", $raw);
                } finally {
                    $s2->close();
                }

                // 3. Context::file() 流式下载
                $s3 = Socket::connect('127.0.0.1', $port);
                try {
                    $s3->write("GET /download HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                    $r3 = self::readRawHttp($s3);
                    self::assertStringContainsString('Content-Length: 21', $r3['head']);
                    self::assertSame('omniphp-on-php-server', $r3['body']);
                } finally {
                    $s3->close();
                }

                // 4. 异常隔离返回 500
                $s4 = Socket::connect('127.0.0.1', $port);
                try {
                    $s4->write("GET /boom HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                    $r4 = self::readRawHttp($s4);
                    self::assertStringContainsString('HTTP/1.1 500 Internal Server Error', $r4['head']);
                    self::assertStringContainsString('Internal Server Error', $r4['body']);
                } finally {
                    $s4->close();
                }
            } finally {
                $server->stop();
                $serveFuture->await();
            }
        });
    }

    /** @return array{head: string, body: string} */
    private static function readRawHttp(Socket $sock): array
    {
        $buf = '';
        while (!str_contains($buf, "\r\n\r\n")) {
            $chunk = $sock->read(8192, 5.0);
            if ($chunk === null || $chunk === '') {
                break;
            }
            $buf .= $chunk;
        }
        [$head, $body] = explode("\r\n\r\n", $buf, 2);
        if (preg_match('/Content-Length:\s*(\d+)/i', $head, $m)) {
            $len = (int) $m[1];
            while (strlen($body) < $len) {
                $more = $sock->read(8192, 5.0);
                if ($more === null || $more === '') {
                    break;
                }
                $body .= $more;
            }
        }
        return ['head' => $head, 'body' => $body];
    }

    private static function readAll(Socket $sock): string
    {
        $out = '';
        while (($chunk = $sock->read(8192, 5.0)) !== null && $chunk !== '') {
            $out .= $chunk;
        }
        return $out;
    }
}
