<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Http;

use Generator;
use OmniPHP\Http\Context;
use OmniPHP\Http\Kernel;
use OmniPHP\Http\Middlewares\ResponseMiddleware;
use OmniPHP\Http\Router;
use OmniPHP\Http\StreamedResponse;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StreamedResponseTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        Router::clear();
        $this->tempDir = sys_get_temp_dir() . '/omniphp_stream_test_' . uniqid('', true);
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        Router::clear();
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
    }

    public function testChunkedStreamEncodesHeadersChunksAndTerminator(): void
    {
        $writer = Context::createMemoryWriter($sink);
        $gen = (static function (): Generator {
            yield 'hello ';
            yield '';
            yield 'world';
        })();

        $stream = new StreamedResponse($gen, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Content-Length' => '999']);
        $stream->send($writer);

        rewind($sink);
        $raw = (string) stream_get_contents($sink);
        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $raw);
        self::assertStringContainsString("Transfer-Encoding: chunked\r\n", $raw);
        self::assertStringContainsString("X-Accel-Buffering: no\r\n", $raw);
        self::assertStringNotContainsString('Content-Length:', $raw);
        self::assertStringContainsString("6\r\nhello \r\n5\r\nworld\r\n0\r\n\r\n", $raw);
    }

    public function testMidStreamExceptionRunsGeneratorFinallyAndOmitsTerminator(): void
    {
        [$serverSock, $clientSock] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $conn = new \Owner888\Server\Connection($serverSock, '127.0.0.1:0');
        $writer = new \Owner888\Server\Http\ResponseWriter($conn);
        $finallyRan = false;

        $stream = new StreamedResponse((static function () use (&$finallyRan): Generator {
            try {
                yield 'first';
                throw new RuntimeException('upstream broken');
            } finally {
                $finallyRan = true;
            }
        })());

        $threw = false;
        try {
            $stream->send($writer);
        } catch (RuntimeException) {
            $threw = true;
        }

        self::assertTrue($threw);
        self::assertTrue($finallyRan);
        self::assertFalse($conn->isOpen(), 'Connection must close mid-stream on exception');

        $raw = (string) stream_get_contents($clientSock);
        fclose($clientSock);
        self::assertStringContainsString("5\r\nfirst\r\n", $raw);
        self::assertStringNotContainsString("0\r\n\r\n", $raw);
    }

    public function testContextFileStreamsContentsWithHeaders(): void
    {
        $filePath = $this->tempDir . '/report.csv';
        file_put_contents($filePath, "id,name\n1,omni\n");

        $writer = Context::createMemoryWriter($sink);
        $req = Context::createRequest('GET', '/download');
        $ctx = new Context($writer, $req);

        $ctx->file($filePath, ['Content-Disposition' => 'attachment; filename="report.csv"']);

        self::assertTrue($ctx->isAborted());
        rewind($sink);
        $raw = (string) stream_get_contents($sink);
        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $raw);
        self::assertStringContainsString('Content-Disposition: attachment; filename="report.csv"', $raw);
        self::assertStringEndsWith("id,name\n1,omni\n", $raw);
    }

    public function testContextFileReturns404WhenMissing(): void
    {
        $writer = Context::createMemoryWriter($sink);
        $req = Context::createRequest('GET', '/missing');
        $ctx = new Context($writer, $req);

        $ctx->file($this->tempDir . '/does-not-exist.bin');

        rewind($sink);
        $raw = (string) stream_get_contents($sink);
        self::assertStringStartsWith("HTTP/1.1 404 Not Found\r\n", $raw);
    }

    public function testKernelAndResponseMiddlewarePassThroughStreamedResponse(): void
    {
        Router::middleware(new ResponseMiddleware(enabled: true));
        Router::get('/stream', static function (Context $ctx): StreamedResponse {
            return new StreamedResponse((static function (): Generator {
                yield 'alpha-';
                yield 'beta';
            })(), 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        });

        $writer = Context::createMemoryWriter($sink);
        $req = Context::createRequest('GET', '/stream');

        Kernel::handle($req, $writer);

        rewind($sink);
        $raw = (string) stream_get_contents($sink);
        self::assertStringContainsString("Transfer-Encoding: chunked\r\n", $raw);
        self::assertStringContainsString("6\r\nalpha-\r\n4\r\nbeta\r\n0\r\n\r\n", $raw);
    }

    public function testContextStreamDirectHelperWorksWithKernel(): void
    {
        Router::middleware(new ResponseMiddleware(enabled: true));
        Router::get('/ctx-stream', static function (Context $ctx): void {
            $ctx->stream((static function (): Generator {
                yield 'one';
                yield 'two';
            })(), 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        });

        $writer = Context::createMemoryWriter($sink);
        $req = Context::createRequest('GET', '/ctx-stream');

        Kernel::handle($req, $writer);

        rewind($sink);
        $raw = (string) stream_get_contents($sink);
        self::assertStringContainsString("3\r\none\r\n3\r\ntwo\r\n0\r\n\r\n", $raw);
    }
}
