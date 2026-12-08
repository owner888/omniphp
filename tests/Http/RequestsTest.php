<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Http;

use OmniPHP\Http\ClientLoop;
use OmniPHP\Requests;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use Owner888\Server\Http\HttpServer;
use Owner888\Server\Http\Request as ServerRequest;
use Owner888\Server\Http\ResponseWriter;
use Owner888\Server\ServerConfig;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class RequestsTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testRequestsRunConcurrentlyOverFiberAndPreserveResponseApi(): void
    {
        Loop::reset();
        $requests = [];
        $inFlight = 0;
        $peak = 0;
        $heartbeat = false;
        $replies = [];

        Async::run(static function () use (&$requests, &$inFlight, &$peak, &$heartbeat, &$replies): void {
            $server = new HttpServer(
                static function (ServerRequest $req, ResponseWriter $res) use (&$requests, &$inFlight, &$peak): void {
                    $requests[] = $req->method . ' ' . $req->target . ' ' . $req->body->all();
                    $peak = max($peak, ++$inFlight);
                    Async::delay(0.03);
                    $res->json(['ok' => true]);
                    $inFlight--;
                },
                new ServerConfig(host: '127.0.0.1', port: 0, drainTimeout: 2.0),
            );
            $server->listen();
            $base = 'http://127.0.0.1:' . $server->port();
            $serveFuture = Async::spawn(static fn () => $server->serve());

            try {
                $finished = 0;
                $f1 = Async::spawn(static function () use ($base, &$replies, &$finished): void {
                    $replies[] = Requests::post($base . '/submit', ['json' => ['message' => 'hello'], 'timeout' => 2]);
                    $finished++;
                });
                $f2 = Async::spawn(static function () use ($base, &$replies, &$finished): void {
                    $replies[] = Requests::get($base . '/get', ['params' => ['q' => 'hello world'], 'timeout' => 2]);
                    $finished++;
                });
                Loop::scheduler()->delay(0.01, static function () use (&$heartbeat, &$finished): void {
                    $heartbeat = $finished === 0;
                });

                $f1->await();
                $f2->await();
            } finally {
                $server->stop();
                $serveFuture->await();
            }
        });

        self::assertTrue($heartbeat, 'Loop timers must run while HTTP requests wait');
        self::assertSame(2, $peak, 'Both requests should be in flight concurrently');
        self::assertCount(2, $replies);
        foreach ($replies as $reply) {
            self::assertTrue($reply->ok(), $reply->error ?? 'Unexpected status');
            self::assertSame(['ok' => true], $reply->json());
            self::assertStringContainsString('application/json', (string) $reply->getContentType());
        }
        self::assertStringContainsString('POST /submit {"message":"hello"}', implode("\n", $requests));
        self::assertStringContainsString('GET /get?q=hello+world', implode("\n", $requests));
    }

    #[RunInSeparateProcess]
    public function testRedirectLimitsAndTotalTimeout(): void
    {
        Loop::reset();
        $replies = [];

        Async::run(static function () use (&$replies): void {
            $server = new HttpServer(
                static function (ServerRequest $req, ResponseWriter $res): void {
                    if ($req->path === '/slow') {
                        Async::delay(0.15);
                        $res->text('late');
                        return;
                    }
                    if ($req->path === '/redirect') {
                        $res->send('', 302, ['Location' => '/final']);
                        return;
                    }
                    $res->text('ok');
                },
                new ServerConfig(host: '127.0.0.1', port: 0, drainTimeout: 2.0),
            );
            $server->listen();
            $base = 'http://127.0.0.1:' . $server->port();
            $serveFuture = Async::spawn(static fn () => $server->serve());

            try {
                $replies[] = Requests::get($base . '/redirect', ['max_redirects' => 1]);
                $replies[] = Requests::get($base . '/redirect', ['follow_redirects' => false]);
                $replies[] = Requests::get($base . '/redirect', ['max_redirects' => 0]);
                $replies[] = Requests::get($base . '/slow', ['timeout' => 0.03]);
            } finally {
                $server->stop();
                $serveFuture->await();
            }
        });

        self::assertSame(200, $replies[0]->statusCode);
        self::assertSame('ok', $replies[0]->text());
        self::assertSame(302, $replies[1]->statusCode);
        self::assertTrue($replies[2]->hasError());
        self::assertTrue($replies[3]->hasError());
        self::assertStringContainsString('tim', strtolower($replies[3]->error ?? ''));
    }

    #[RunInSeparateProcess]
    public function testClientLoopCanRunOutsideFiber(): void
    {
        Loop::reset();
        $result = ClientLoop::run(static function (): string {
            Async::delay(0.005);
            return 'master-ok';
        });

        self::assertSame('master-ok', $result);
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
