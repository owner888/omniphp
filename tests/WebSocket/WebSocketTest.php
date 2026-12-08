<?php

declare(strict_types=1);

namespace OmniPHP\Tests\WebSocket;

use OmniPHP\WebSocket\Broadcaster;
use OmniPHP\WebSocket\Context;
use OmniPHP\WebSocket\Gateway;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use Owner888\Http\WebSocket as WsClient;
use Owner888\Server\Http\HttpServer;
use Owner888\Server\Http\Request as ServerRequest;
use Owner888\Server\Http\ResponseWriter;
use Owner888\Server\ServerConfig;
use PHPUnit\Framework\TestCase;

final class WebSocketTest extends TestCase
{
    protected function setUp(): void
    {
        Loop::reset();
        Broadcaster::reset();
    }

    protected function tearDown(): void
    {
        Gateway::stopSweeper();
        Broadcaster::reset();
        Loop::reset();
    }

    public function testContextMockAndAttributes(): void
    {
        $ctx = Context::mock([
            'action' => 'chat',
            'room_id' => 101,
            'message' => 'Hello OmniPHP WebSocket!',
        ], uid: 8888);

        $this->assertSame('chat', $ctx->action());
        $this->assertSame(101, $ctx->input('room_id'));
        $this->assertSame('Hello OmniPHP WebSocket!', $ctx->input('message'));
        $this->assertSame(8888, $ctx->uid());
        $this->assertSame('chat', $ctx->all()['action']);

        $ctx->set('session_id', 'sess_abc');
        $this->assertTrue($ctx->has('session_id'));
        $this->assertSame('sess_abc', $ctx->get('session_id'));

        $this->assertTrue($ctx->emit('chat_ack', ['status' => 'delivered']));
        $this->assertCount(1, $ctx->sentMessages);
        $this->assertStringContainsString('chat_ack', $ctx->sentMessages[0]);

        $this->assertTrue($ctx->error('权限不足', 403));
        $this->assertCount(2, $ctx->sentMessages);
        $this->assertStringContainsString('权限不足', $ctx->sentMessages[1]);
    }

    public function testGatewayBroadcasterUnicastAndSweepOverNativeFiber(): void
    {
        Async::run(static function (): void {
            $server = new HttpServer(
                static function (ServerRequest $req, ResponseWriter $res): void {
                    $ws = $res->upgrade($req);
                    Gateway::handle($ws, static function (Context $ctx): void {
                        if ($ctx->action() === 'auth') {
                            $ctx->bindUid((int) $ctx->input('uid'));
                            $ctx->emit('auth_ok', ['uid' => $ctx->uid()]);
                        }
                    });
                },
                new ServerConfig(host: '127.0.0.1', port: 0, drainTimeout: 2.0),
            );
            $server->listen();
            $port = $server->port();
            $serveFuture = Async::spawn(static fn () => $server->serve());

            try {
                $c1 = WsClient::connect("ws://127.0.0.1:{$port}/ws", [], timeout: 3.0);
                $c2 = WsClient::connect("ws://127.0.0.1:{$port}/ws", [], timeout: 3.0);
                try {
                    $c1->send(json_encode(['action' => 'auth', 'uid' => 1001]));
                    $c2->send(json_encode(['action' => 'auth', 'uid' => 1002]));
                    self::assertSame('auth_ok', json_decode((string) $c1->receive(timeout: 3.0), true)['type'] ?? null);
                    self::assertSame('auth_ok', json_decode((string) $c2->receive(timeout: 3.0), true)['type'] ?? null);
                    self::assertSame(2, Broadcaster::count());

                    // Broadcast to both
                    self::assertSame(2, Broadcaster::broadcast('system_alert', ['text' => 'hi']));
                    self::assertSame('system_alert', json_decode((string) $c1->receive(timeout: 3.0), true)['type'] ?? null);
                    self::assertSame('system_alert', json_decode((string) $c2->receive(timeout: 3.0), true)['type'] ?? null);

                    // Unicast to 1001
                    self::assertTrue(Broadcaster::sendToUid(1001, 'personal_msg', ['text' => 'dm']));
                    self::assertSame('personal_msg', json_decode((string) $c1->receive(timeout: 3.0), true)['type'] ?? null);

                    // Mark connection 2 stale and sweep
                    foreach (Broadcaster::allConnections() as $conn) {
                        if (Broadcaster::uidOf($conn) === 1002) {
                            Broadcaster::touch($conn, time() - 120);
                        }
                    }
                    self::assertSame(1, Broadcaster::sweep(60));
                    self::assertSame(1, Broadcaster::count());
                } finally {
                    $c1->close();
                    $c2->close();
                }
            } finally {
                $server->stop();
                $serveFuture->await();
            }
        });
    }
}
