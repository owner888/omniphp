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
        FiberServer::clearServices();
        $this->tempDir = sys_get_temp_dir() . '/omniphp_fiber_srv_' . uniqid('', true);
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        Router::clear();
        FiberServer::clearWebSockets();
        FiberServer::clearServices();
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
            self::assertStringContainsString('PHP-SERVER', $out);
            self::assertStringContainsString('OmniPHP-HTTP', $out);
            self::assertStringContainsString('Start success.', $out);

            [$statusExit, $statusOut] = $exec('php ' . escapeshellarg($script) . ' status');
            self::assertSame(0, $statusExit);
            self::assertStringContainsString('GLOBAL STATUS', $statusOut);
            self::assertStringContainsString('Active Workers: 2', $statusOut);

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

    public function testMultiServiceCliHttpWebSocketAndBackgroundWorker(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('pcntl/posix extensions required');
        }

        $pickPort = static function (): int {
            $probe = stream_socket_server('tcp://127.0.0.1:0');
            self::assertNotFalse($probe);
            $name = stream_socket_get_name($probe, false);
            fclose($probe);
            self::assertIsString($name);
            return (int) substr($name, strrpos($name, ':') + 1);
        };

        $httpPort = $pickPort();
        $wsPort = $pickPort();
        $tcpPort = $pickPort();
        $pidPath = $this->tempDir . '/multi_omni.pid';
        $logPath = $this->tempDir . '/multi_omni.log';
        $script = $this->tempDir . '/multi_omni_server.php';
        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');

        $code = <<<PHP
<?php
declare(strict_types=1);
require {$this->export($autoload)};

use OmniPHP\\Http\\Context;
use OmniPHP\\Http\\FiberServer;
use OmniPHP\\Http\\Router;
use Owner888\\Async\\AbortSignal;
use Owner888\\Async\\Async;
use Owner888\\Server\\Connection;
use Owner888\\Server\\Http\\Request as ServerRequest;
use Owner888\\Server\\Process\\SupervisorConfig;
use Owner888\\Server\\ServerConfig;
use Owner888\\Server\\WebSocket\\WebSocketConnection;

Router::get('/api/ping', static fn (Context \$ctx): array => ['service' => 'AI-HTTP-Server', 'ok' => true]);

FiberServer::addWebSocketService(
    name: 'IM-Chat-WS',
    server: new ServerConfig(host: '127.0.0.1', port: {$wsPort}, drainTimeout: 2.0),
    handler: static function (WebSocketConnection \$ws, ServerRequest \$req): void {
        foreach (\$ws->messages(5.0) as \$frame) {
            \$ws->sendText('im:' . \$frame->payload);
        }
    },
    count: 1,
);

FiberServer::addTcpService(
    name: 'MQTT-Broker',
    server: new ServerConfig(host: '127.0.0.1', port: {$tcpPort}, drainTimeout: 2.0),
    handler: static function (Connection \$conn, AbortSignal \$stop): void {
        \$line = \$conn->readUntil("\n", 1024, 5.0, \$stop);
        if (\$line !== null) {
            \$conn->write("MQTT-OK:{\$line}\n", 5.0);
        }
    },
    count: 1,
    protocol: 'mqtt',
);

FiberServer::addWorker(
    name: 'Queue-Worker',
    runner: static function (int \$idx, AbortSignal \$signal): void {
        while (!\$signal->aborted()) {
            Async::delay(0.03);
        }
    },
    count: 1,
);

exit(FiberServer::cli(
    \$argv,
    new SupervisorConfig(
        server: new ServerConfig(host: '127.0.0.1', port: {$httpPort}, drainTimeout: 2.0),
        workers: 2,
        pidFile: {$this->export($pidPath)},
        logFile: {$this->export($logPath)},
    ),
    serviceName: 'AI-HTTP-Server',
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
            // 1. start -d displays all 4 services
            [$exit, $out] = $exec('php ' . escapeshellarg($script) . ' start -d');
            self::assertSame(0, $exit, "multi start -d failed: {$out}");
            self::assertStringContainsString('AI-HTTP-Server', $out);
            self::assertStringContainsString('IM-Chat-WS', $out);
            self::assertStringContainsString('MQTT-Broker', $out);
            self::assertStringContainsString('Queue-Worker', $out);

            // 2. status lists all 5 live workers
            [$statusExit, $statusOut] = $exec('php ' . escapeshellarg($script) . ' status');
            self::assertSame(0, $statusExit);
            self::assertStringContainsString('Active Workers: 5', $statusOut);
            self::assertStringContainsString('AI-HTTP-Server', $statusOut);
            self::assertStringContainsString('IM-Chat-WS', $statusOut);
            self::assertStringContainsString('MQTT-Broker', $statusOut);
            self::assertStringContainsString('Queue-Worker', $statusOut);

            // 3. HTTP service responds
            $sock = stream_socket_client("tcp://127.0.0.1:{$httpPort}", $errno, $errstr, 3.0);
            self::assertNotFalse($sock);
            fwrite($sock, "GET /api/ping HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
            $raw = (string) stream_get_contents($sock);
            fclose($sock);
            self::assertStringContainsString('"service": "AI-HTTP-Server"', $raw);

            // 4. Dedicated WebSocket service responds via owner888/php-http WebSocket client
            Async::run(static function () use ($wsPort): void {
                $client = PhpHttpWebSocket::connect("ws://127.0.0.1:{$wsPort}/chat", [], timeout: 5.0);
                try {
                    $client->send('hello');
                    self::assertSame('im:hello', $client->receive(timeout: 5.0));
                    $client->close(1000, 'done');
                } finally {
                    $client->close();
                }
            });

            // 5. Generic TCP / MQTT service responds
            $tcpSock = stream_socket_client("tcp://127.0.0.1:{$tcpPort}", $errno, $errstr, 3.0);
            self::assertNotFalse($tcpSock);
            fwrite($tcpSock, "PINGREQ\n");
            self::assertSame("MQTT-OK:PINGREQ\n", fgets($tcpSock, 1024));
            fclose($tcpSock);

            // 6. Non-upgrade HTTP request to dedicated WS port gets 426 Upgrade Required
            $wsSock = stream_socket_client("tcp://127.0.0.1:{$wsPort}", $errno, $errstr, 3.0);
            self::assertNotFalse($wsSock);
            fwrite($wsSock, "GET / HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
            $wsRaw = (string) stream_get_contents($wsSock);
            fclose($wsSock);
            self::assertStringContainsString('426 Upgrade Required', $wsRaw);

            // 7. stop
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
