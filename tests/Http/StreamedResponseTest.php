<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Http;

use Generator;
use OmniPHP\Http\Context;
use OmniPHP\Http\Kernel;
use OmniPHP\Http\Middlewares\ResponseMiddleware;
use OmniPHP\Http\Router;
use OmniPHP\Http\StreamedResponse;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Chunk;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;

/**
 * 可控伪 TcpConnection，用于验证流式发送、背压挂起与断连清理。
 */
final class RecordingTcpConnection extends TcpConnection
{
    /** @var list<mixed> */
    public array $sent = [];

    public bool $closed = false;

    /** @var ?\Closure(self, mixed): (bool|null) */
    public ?\Closure $onSend = null;

    public function __construct()
    {
        $this->status = self::STATUS_ESTABLISHED;
    }

    #[\Override]
    public function send(mixed $sendBuffer, bool $raw = false): bool|null
    {
        if ($this->status !== self::STATUS_ESTABLISHED) {
            return false;
        }
        $this->sent[] = $sendBuffer;
        if ($this->onSend !== null) {
            return ($this->onSend)($this, $sendBuffer);
        }
        return true;
    }

    #[\Override]
    public function close(mixed $data = null, bool $raw = false): void
    {
        if ($data !== null) {
            $this->send($data, $raw);
        }
        $this->closed = true;
        $this->status = self::STATUS_CLOSED;
        if ($this->onClose !== null) {
            ($this->onClose)($this);
        }
    }

    public function triggerBufferFull(): void
    {
        if ($this->onBufferFull !== null) {
            ($this->onBufferFull)($this);
        }
    }

    public function triggerBufferDrain(): void
    {
        if ($this->onBufferDrain !== null) {
            ($this->onBufferDrain)($this);
        }
    }

    public function simulateDisconnect(): void
    {
        $this->closed = true;
        $this->status = self::STATUS_CLOSED;
        if ($this->onClose !== null) {
            ($this->onClose)($this);
        }
    }
}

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
        $conn = new RecordingTcpConnection();
        $gen = (static function (): Generator {
            yield 'hello ';
            yield ''; // 空串应跳过，不得提前发送 0\r\n\r\n
            yield new Chunk(''); // 空 Chunk 也应跳过
            yield 'world';
        })();

        $response = new StreamedResponse($gen, 200, [
            'content-type' => 'text/plain; charset=utf-8',
            'content-length' => '999', // 必须被剥离，防双 Header
            'X-Custom' => 'ok',
        ]);

        $response->send($conn);

        self::assertCount(4, $conn->sent);
        self::assertInstanceOf(Response::class, $conn->sent[0]);
        self::assertInstanceOf(Chunk::class, $conn->sent[1]);
        self::assertInstanceOf(Chunk::class, $conn->sent[2]);
        self::assertInstanceOf(Chunk::class, $conn->sent[3]);

        $rawHeaders = (string) $conn->sent[0];
        self::assertStringContainsString("HTTP/1.1 200 OK\r\n", $rawHeaders);
        self::assertStringContainsString("Content-Type: text/plain; charset=utf-8\r\n", $rawHeaders);
        self::assertStringContainsString("Transfer-Encoding: chunked\r\n", $rawHeaders);
        self::assertStringContainsString("X-Accel-Buffering: no\r\n", $rawHeaders);
        self::assertStringContainsString("X-Custom: ok\r\n", $rawHeaders);
        self::assertStringNotContainsString('Content-Length', $rawHeaders);

        self::assertSame("6\r\nhello \r\n", (string) $conn->sent[1]);
        self::assertSame("5\r\nworld\r\n", (string) $conn->sent[2]);
        self::assertSame("0\r\n\r\n", (string) $conn->sent[3]);
        self::assertFalse($conn->closed);
    }

    public function testBackpressureSuspendsProducerUntilBufferDrains(): void
    {
        Loop::reset();
        $produced = [];
        $drainTriggered = false;
        $producedBeforeDrain = 0;

        Async::run(static function () use (&$produced, &$drainTriggered, &$producedBeforeDrain): void {
            $conn = new RecordingTcpConnection();
            $chunkCount = 0;

            $conn->onSend = static function (RecordingTcpConnection $c, mixed $frame) use (&$chunkCount, &$produced, &$producedBeforeDrain, &$drainTriggered): ?bool {
                if ($frame instanceof Chunk && (string) $frame !== "0\r\n\r\n") {
                    $chunkCount++;
                    if ($chunkCount === 1) {
                        $c->triggerBufferFull();
                        Loop::scheduler()->delay(0.01, static function () use ($c, &$produced, &$producedBeforeDrain, &$drainTriggered): void {
                            $producedBeforeDrain = count($produced);
                            $drainTriggered = true;
                            $c->triggerBufferDrain();
                        });
                        return null;
                    }
                }
                return true;
            };

            $stream = new StreamedResponse((static function () use (&$produced): Generator {
                foreach (['chunk-1', 'chunk-2', 'chunk-3'] as $item) {
                    $produced[] = $item;
                    yield $item;
                }
            })());

            $stream->send($conn);

            self::assertSame(['chunk-1', 'chunk-2', 'chunk-3'], $produced);
            self::assertCount(5, $conn->sent);
            self::assertSame("0\r\n\r\n", (string) $conn->sent[4]);
        });

        self::assertTrue($drainTriggered);
        self::assertSame(1, $producedBeforeDrain);
    }

    public function testDisconnectDuringBackpressureCleansUpGeneratorImmediately(): void
    {
        Loop::reset();
        $produced = [];
        $finallyRanBeforeSendReturns = false;
        $prevOnCloseCalled = false;

        Async::run(static function () use (&$produced, &$finallyRanBeforeSendReturns, &$prevOnCloseCalled): void {
            $conn = new RecordingTcpConnection();
            $conn->onClose = static function () use (&$prevOnCloseCalled): void {
                $prevOnCloseCalled = true;
            };

            $chunkCount = 0;
            $conn->onSend = static function (RecordingTcpConnection $c, mixed $frame) use (&$chunkCount): ?bool {
                if ($frame instanceof Chunk) {
                    $chunkCount++;
                    if ($chunkCount === 1) {
                        $c->triggerBufferFull();
                        Loop::scheduler()->delay(0.01, static function () use ($c): void {
                            $c->simulateDisconnect();
                        });
                        return null;
                    }
                }
                return true;
            };

            $finallyRan = false;
            // 特意把 $stream 留在作用域内，验证 send() 返回前 Generator::finally 就已立即触发
            $stream = new StreamedResponse((static function () use (&$produced, &$finallyRan): Generator {
                try {
                    foreach (['c1', 'c2', 'c3'] as $item) {
                        $produced[] = $item;
                        yield $item;
                    }
                } finally {
                    $finallyRan = true;
                }
            })());

            $stream->send($conn);
            $finallyRanBeforeSendReturns = $finallyRan;

            self::assertCount(2, $conn->sent); // Response + 第 1 块，无终止块
        });

        self::assertSame(['c1'], $produced);
        self::assertTrue($finallyRanBeforeSendReturns, 'send() 返回前 Generator::finally 必须已执行');
        self::assertTrue($prevOnCloseCalled, '连接原有 onClose 回调必须链式触发');
    }

    public function testRestoresExistingConnectionCallbacksAfterNormalCompletion(): void
    {
        $conn = new RecordingTcpConnection();
        $origClose = static function (): void {};
        $origFull = static function (): void {};
        $origDrain = static function (): void {};

        $conn->onClose = $origClose;
        $conn->onBufferFull = $origFull;
        $conn->onBufferDrain = $origDrain;

        $stream = new StreamedResponse(['a', 'b']);
        $stream->send($conn);

        self::assertSame($origClose, $conn->onClose);
        self::assertSame($origFull, $conn->onBufferFull);
        self::assertSame($origDrain, $conn->onBufferDrain);
    }

    public function testMidStreamExceptionClosesConnectionWithoutTerminator(): void
    {
        $conn = new RecordingTcpConnection();
        $finallyRan = false;

        $stream = new StreamedResponse((static function () use (&$finallyRan): Generator {
            try {
                yield 'first';
                throw new RuntimeException('upstream broken');
            } finally {
                $finallyRan = true;
            }
        })());

        $stream->send($conn);

        self::assertTrue($finallyRan);
        self::assertCount(2, $conn->sent); // Response + first，无 0\r\n\r\n
        self::assertTrue($conn->closed);
    }

    public function testContextFileDelegatesToWorkermanWithFile(): void
    {
        $filePath = $this->tempDir . '/report.csv';
        file_put_contents($filePath, "id,name\n1,omni\n");

        $conn = new RecordingTcpConnection();
        $req = new Request("GET /download HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
        $ctx = new Context($conn, $req);

        $ctx->file($filePath, ['Content-Disposition' => 'attachment; filename="report.csv"']);

        self::assertTrue($ctx->isAborted());
        self::assertCount(1, $conn->sent);
        self::assertInstanceOf(Response::class, $conn->sent[0]);
        self::assertSame(['file' => $filePath, 'offset' => 0, 'length' => 0], $conn->sent[0]->file);
        self::assertStringContainsString('Content-Disposition: attachment; filename="report.csv"', (string) $conn->sent[0]);
    }

    public function testContextFileReturns404WhenMissing(): void
    {
        $conn = new RecordingTcpConnection();
        $req = new Request("GET /missing HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
        $ctx = new Context($conn, $req);

        $ctx->file($this->tempDir . '/does-not-exist.bin');

        self::assertCount(1, $conn->sent);
        self::assertInstanceOf(Response::class, $conn->sent[0]);
        self::assertSame(404, $conn->sent[0]->getStatusCode());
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

        $conn = new RecordingTcpConnection();
        $req = new Request("GET /stream HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");

        Kernel::handle($conn, $req);

        self::assertCount(4, $conn->sent);
        self::assertInstanceOf(Response::class, $conn->sent[0]);
        self::assertStringContainsString("Transfer-Encoding: chunked\r\n", (string) $conn->sent[0]);
        self::assertSame("6\r\nalpha-\r\n", (string) $conn->sent[1]);
        self::assertSame("4\r\nbeta\r\n", (string) $conn->sent[2]);
        self::assertSame("0\r\n\r\n", (string) $conn->sent[3]);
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

        $conn = new RecordingTcpConnection();
        $req = new Request("GET /ctx-stream HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");

        Kernel::handle($conn, $req);

        self::assertCount(4, $conn->sent);
        self::assertInstanceOf(Response::class, $conn->sent[0]);
        self::assertSame("3\r\none\r\n", (string) $conn->sent[1]);
        self::assertSame("3\r\ntwo\r\n", (string) $conn->sent[2]);
        self::assertSame("0\r\n\r\n", (string) $conn->sent[3]);
    }
}
