<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Http;

use OmniPHP\Http\Context;
use OmniPHP\Http\FiberServer;
use OmniPHP\Http\Router;
use Owner888\Async\Async;
use Owner888\Async\Loop;
use Owner888\Async\Socket;
use Owner888\Http\WebSocket as PhpHttpWebSocket;
use Owner888\Server\Http\Request as ServerRequest;
use Owner888\Server\ServerConfig;
use Owner888\Server\WebSocket\WebSocketConnection;
use PHPUnit\Framework\TestCase;

final class FiberServerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        Loop::reset();
        Router::clear();
        FiberServer::clearWebSockets();
        $this->tempDir = sys_get_temp_dir() . '/omniphp_fiber_srv_' . uniqid('', true);
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        Router::clear();
        FiberServer::clearWebSockets();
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

    public function testSamePortHttpAndWebSocketCoexistence(): void
    {
        Router::get('/health', static fn (Context $ctx): array => ['status' => 'up']);

        FiberServer::websocket('/ws/echo', static function (WebSocketConnection $ws, ServerRequest $req): void {
            foreach ($ws->messages(5.0) as $frame) {
                $ws->sendText('ws:' . $frame->payload);
            }
        });

        Async::run(static function (): void {
            $server = FiberServer::create(new ServerConfig(host: '127.0.0.1', port: 0, drainTimeout: 2.0));
            $server->listen();
            $port = $server->port();
            $serveFuture = Async::spawn(static fn () => $server->serve());

            try {
                // 1. HTTP route via OmniPHP Router
                $s = Socket::connect('127.0.0.1', $port);
                try {
                    $s->write("GET /health HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
                    $raw = '';
                    while (($chunk = $s->read(4096, 5.0)) !== null && $chunk !== '') {
                        $raw .= $chunk;
                    }
                    self::assertStringContainsString('HTTP/1.1 200 OK', $raw);
                    self::assertStringContainsString('"status": "up"', $raw);
                } finally {
                    $s->close();
                }

                // 2. WebSocket endpoint on the exact same port using owner888/php-http client
                $client = PhpHttpWebSocket::connect("ws://127.0.0.1:{$port}/ws/echo", [], timeout: 5.0);
                try {
                    $client->send('omni-fiber');
                    self::assertSame('ws:omni-fiber', $client->receive(timeout: 5.0));
                    $client->close(1000, 'bye');
                } finally {
                    $client->close();
                }
            } finally {
                $server->stop();
                $serveFuture->await();
            }
        });
    }

    public function testFiberServerCliDaemonLifecycle(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('pcntl/posix extensions required');
        }

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $name = stream_socket_get_name($probe, false);
        fclose($probe);
        self::assertIsString($name);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        $pidPath = $this->tempDir . '/omni.pid';
        $logPath = $this->tempDir . '/omni.log';
        $script = $this->tempDir . '/omni_server.php';
        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');

        $code = <<<PHP
<?php
declare(strict_types=1);
require {$this->export($autoload)};

use OmniPHP\\Http\\Context;
use OmniPHP\\Http\\FiberServer;
use OmniPHP\\Http\\Router;
use Owner888\\Server\\Process\\SupervisorConfig;
use Owner888\\Server\\ServerConfig;

Router::get('/ping', static fn (Context \$ctx): array => ['pong' => true, 'pid' => getmypid()]);

exit(FiberServer::cli(
    \$argv,
    new SupervisorConfig(
        server: new ServerConfig(host: '127.0.0.1', port: {$port}, drainTimeout: 2.0),
        workers: 2,
        pidFile: {$this->export($pidPath)},
        logFile: {$this->export($logPath)},
    ),
));
PHP;
        file_put_contents($script, $code);

        $exec = static function (string $cmd): array {
            $lines = [];
            $exit = 0;
            exec($cmd . ' 2>&1', $lines, $exit);
            return [$exit, implode("\n", $lines)];
        };

        try {
            [$exit, $out] = $exec('php ' . escapeshellarg($script) . ' start -d');
            self::assertSame(0, $exit, "start -d failed: {$out}");

            $deadline = microtime(true) + 4.0;
            while (microtime(true) < $deadline) {
                if (is_file($logPath) && str_contains((string) file_get_contents($logPath), 'started 2 worker(s)')) {
                    break;
                }
                usleep(20_000);
            }

            $sock = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 3.0);
            self::assertNotFalse($sock);
            fwrite($sock, "GET /ping HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
            $raw = (string) stream_get_contents($sock);
            fclose($sock);
            self::assertStringContainsString('"pong": true', $raw);

            [$reloadExit] = $exec('php ' . escapeshellarg($script) . ' reload');
            self::assertSame(0, $reloadExit);

            [$stopExit] = $exec('php ' . escapeshellarg($script) . ' stop');
            self::assertSame(0, $stopExit);
        } finally {
            $exec('php ' . escapeshellarg($script) . ' stop');
        }
    }

    private function export(mixed $value): string
    {
        return var_export($value, true);
    }
}
