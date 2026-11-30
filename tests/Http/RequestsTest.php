<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Http;

use OmniPHP\Http\ClientLoop;
use OmniPHP\Requests;
use Owner888\Async\AsyncError;
use Owner888\Async\Loop;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Workerman\Events\Fiber;
use Workerman\Worker;

final class RequestsTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testRequestsYieldToWorkermanAndPreserveResponseApi(): void
    {
        $loop = new Fiber();
        Worker::$globalEvent = $loop;
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        stream_set_blocking($server, false);
        $address = stream_socket_get_name($server, false);
        $requests = [];
        $replies = [];
        $inFlight = 0;
        $peak = 0;
        $loop->onReadable($server, function ($listener) use ($loop, &$requests, &$inFlight, &$peak): void {
            $connection = stream_socket_accept($listener, 0);
            if ($connection === false) {
                return;
            }
            stream_set_blocking($connection, false);
            $buffer = '';
            $loop->onReadable($connection, function ($stream) use ($loop, &$buffer, &$requests, &$inFlight, &$peak): void {
                $buffer .= fread($stream, 8192);
                if (!str_contains($buffer, "\r\n\r\n")) {
                    return;
                }
                [$head, $body] = explode("\r\n\r\n", $buffer, 2);
                preg_match('/^content-length:\s*(\d+)/mi', $head, $length);
                if (strlen($body) < (int)($length[1] ?? 0)) {
                    return;
                }
                $loop->offReadable($stream);
                $requests[] = $buffer;
                $peak = max($peak, ++$inFlight);
                $loop->delay(0.03, function () use ($stream, &$inFlight): void {
                    $payload = '{"ok":true}';
                    fwrite($stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($payload) . "\r\nConnection: close\r\n\r\n" . $payload);
                    fclose($stream);
                    $inFlight--;
                });
            });
        });
        $finished = 0;
        $done = function () use (&$finished, $loop, $server): void {
            if (++$finished === 2) {
                $loop->offReadable($server);
            }
        };
        $loop->delay(0, function () use ($address, &$replies, $done): void {
            $replies[] = Requests::post('http://' . $address . '/submit', ['json' => ['message' => 'hello'], 'timeout' => 2]);
            $done();
        });
        $loop->delay(0, function () use ($address, &$replies, $done): void {
            $replies[] = Requests::get('http://' . $address . '/get', ['params' => ['q' => 'hello world'], 'timeout' => 2]);
            $done();
        });
        $heartbeat = false;
        $loop->delay(0.01, function () use (&$heartbeat, &$finished): void {
            $heartbeat = $finished === 0;
        });
        $loop->run();
        fclose($server);
        Worker::$globalEvent = null;

        self::assertTrue($heartbeat, 'Revolt timers must run while HTTP requests wait');
        self::assertSame(2, $peak, 'Both requests should be in flight concurrently');
        self::assertCount(2, $replies);
        foreach ($replies as $reply) {
            self::assertTrue($reply->ok(), $reply->error ?? 'Unexpected status');
            self::assertSame(['ok' => true], $reply->json());
            self::assertSame('application/json', $reply->getContentType());
        }
        self::assertStringContainsString('POST /submit', implode("\n", $requests));
        self::assertStringContainsString('{"message":"hello"}', implode("\n", $requests));
        self::assertStringContainsString('GET /get?q=hello+world', implode("\n", $requests));
        self::assertInstanceOf(ClientLoop::class, Loop::scheduler());
        $this->expectException(AsyncError::class);
        Loop::get();
    }

    #[RunInSeparateProcess]
    public function testRedirectLimitsAndTotalTimeout(): void
    {
        $loop = new Fiber();
        Worker::$globalEvent = $loop;
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        stream_set_blocking($server, false);
        $address = stream_socket_get_name($server, false);
        $loop->onReadable($server, function ($listener) use ($loop): void {
            $connection = stream_socket_accept($listener, 0);
            if ($connection === false) {
                return;
            }
            stream_set_blocking($connection, false);
            $buffer = '';
            $loop->onReadable($connection, function ($stream) use ($loop, &$buffer): void {
                $buffer .= fread($stream, 8192);
                if (!str_contains($buffer, "\r\n\r\n")) {
                    return;
                }
                $loop->offReadable($stream);
                if (str_starts_with($buffer, 'GET /slow ')) {
                    $loop->delay(0.15, static fn () => fclose($stream));
                    return;
                }
                $reply = str_starts_with($buffer, 'GET /redirect ')
                    ? "HTTP/1.1 302 Found\r\nLocation: /final\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"
                    : "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok";
                fwrite($stream, $reply);
                fclose($stream);
            });
        });
        $replies = [];
        $loop->delay(0, function () use ($address, $loop, $server, &$replies): void {
            $base = 'http://' . $address;
            $replies[] = Requests::get($base . '/redirect', ['max_redirects' => 1]);
            $replies[] = Requests::get($base . '/redirect', ['follow_redirects' => false]);
            $replies[] = Requests::get($base . '/redirect', ['max_redirects' => 0]);
            $replies[] = Requests::get($base . '/slow', ['timeout' => 0.03]);
            $loop->offReadable($server);
        });
        $loop->run();
        fclose($server);
        Worker::$globalEvent = null;

        self::assertSame(200, $replies[0]->statusCode);
        self::assertSame('ok', $replies[0]->text());
        self::assertSame(302, $replies[1]->statusCode);
        self::assertTrue($replies[2]->hasError());
        self::assertTrue($replies[3]->hasError());
        self::assertStringContainsString('tim', strtolower($replies[3]->error ?? ''));
    }

    #[RunInSeparateProcess]
    public function testMasterProcessCanRunClientLoopBeforeWorkerStart(): void
    {
        ClientLoop::install();
        Worker::$globalEvent = null;

        $result = ClientLoop::run(static function (): string {
            \Owner888\Async\Async::delay(0.005);
            return 'master-ok';
        });

        self::assertSame('master-ok', $result);
        self::assertInstanceOf(ClientLoop::class, Loop::scheduler());
    }

    public function testResponseJsonDetectionIsCaseInsensitive(): void
    {
        class_exists(Requests::class);
        $response = new \OmniPHP\Response(200, '{"a":1}', ['content-type' => 'Application/JSON; charset=utf-8']);
        self::assertTrue($response->isJson());
        self::assertSame(['a' => 1], $response->json());
    }

    public function testUnverifiedTlsIsRejectedWithoutNetworkAccess(): void
    {
        $response = Requests::get('https://example.invalid', ['verify_ssl' => false]);
        self::assertTrue($response->hasError());
        self::assertSame(0, $response->statusCode);
    }
}
