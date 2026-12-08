<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Http;

use OmniPHP\Http\Context;
use OmniPHP\Http\Router;
use PHPUnit\Framework\TestCase;

final class StaticServerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        Router::clear();
        $this->tempDir = sys_get_temp_dir() . '/omniphp_static_test_' . uniqid();
        mkdir($this->tempDir . '/assets', 0777, true);
        file_put_contents($this->tempDir . '/assets/app.js', 'console.log("omniphp");');
        file_put_contents($this->tempDir . '/index.html', '<h1>Hello OmniPHP SPA</h1>');
    }

    protected function tearDown(): void
    {
        foreach ([$this->tempDir . '/assets/app.js', $this->tempDir . '/index.html'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        if (is_dir($this->tempDir . '/assets')) {
            rmdir($this->tempDir . '/assets');
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
        Router::clear();
    }

    public function testStaticDirectoryServing(): void
    {
        Router::static('/assets', $this->tempDir . '/assets');

        $writer = Context::createMemoryWriter($sink);
        $req = Context::createRequest('GET', '/assets/app.js');
        Router::dispatch($writer, $req);

        rewind($sink);
        $raw = (string) stream_get_contents($sink);
        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $raw);
        $this->assertStringContainsString('application/javascript', $raw);
        $this->assertStringEndsWith('console.log("omniphp");', $raw);
    }

    public function testStaticFileServing(): void
    {
        Router::staticFile('/', $this->tempDir . '/index.html');

        $writer = Context::createMemoryWriter($sink);
        $req = Context::createRequest('GET', '/');
        Router::dispatch($writer, $req);

        rewind($sink);
        $raw = (string) stream_get_contents($sink);
        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $raw);
        $this->assertStringContainsString('<h1>Hello OmniPHP SPA</h1>', $raw);
    }
}
