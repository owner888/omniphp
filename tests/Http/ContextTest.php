<?php

declare(strict_types=1);

namespace OmniPHP\Tests\Http;

use OmniPHP\Http\Context;
use OmniPHP\Http\Router;
use PHPUnit\Framework\TestCase;

class CustomGameContext extends Context
{
    public function customPlayerId(): int
    {
        return 777;
    }
}

final class ContextTest extends TestCase
{
    public function testMockGetRequest(): void
    {
        $ctx = Context::mock(['name' => 'Omni', 'page' => '2'], ['X-App-Version' => '1.0.0']);

        $this->assertSame('Omni', $ctx->query('name'));
        $this->assertSame('2', $ctx->input('page'));
        $this->assertSame('1.0.0', $ctx->header('X-App-Version'));
        $this->assertSame('GET', $ctx->method());

        $ctx->set('user_id', 42);
        $this->assertTrue($ctx->has('user_id'));
        $this->assertSame(42, $ctx->get('user_id'));
    }

    public function testMockPostRequest(): void
    {
        $ctx = Context::mock(['action' => 'login', 'token' => 'abc'], [], 'POST');

        $this->assertSame('login', $ctx->post('action'));
        $this->assertSame('abc', $ctx->input('token'));
        $this->assertSame('POST', $ctx->method());
    }

    public function testRouterCustomContextClassInjection(): void
    {
        Router::clear();
        Router::setContextClass(CustomGameContext::class);

        $invokedContext = null;
        Router::get('/game/profile', function (CustomGameContext $ctx) use (&$invokedContext) {
            $invokedContext = $ctx;
            return ['player' => $ctx->customPlayerId()];
        });

        $writer = Context::createMemoryWriter();
        $req = Context::createRequest('GET', '/game/profile');
        $res = Router::dispatch($writer, $req);

        $this->assertSame(['player' => 777], $res);
        $this->assertInstanceOf(CustomGameContext::class, $invokedContext);
        $this->assertSame(777, $invokedContext->customPlayerId());
        Router::clear();
    }

    public function testHostWithoutPortSessionIdAndMultipartUpload(): void
    {
        $boundary = '----OmniTestBoundary';
        $multipart = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"title\"\r\n\r\n"
            . "Hello Book\r\n"
            . "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"book\"; filename=\"demo.txt\"\r\n"
            . "Content-Type: text/plain\r\n\r\n"
            . "chapter 1\r\n"
            . "--{$boundary}--\r\n";

        $req = Context::createRequest(
            method: 'POST',
            path: '/upload?lang=en',
            headers: [
                'Host'         => 'omniphp.com:9527',
                'Cookie'       => 'foo=bar; PHPSESSID=sess_xyz123',
                'Content-Type' => "multipart/form-data; boundary={$boundary}",
            ],
            body: $multipart,
        );
        $ctx = new Context(Context::createMemoryWriter(), $req);

        self::assertSame('omniphp.com:9527', $ctx->host());
        self::assertSame('omniphp.com', $ctx->host(true));
        self::assertSame('lang=en', $ctx->queryString());
        self::assertSame('sess_xyz123', \OmniPHP\Http\Session::getSessionId($req));
        self::assertSame('sess_xyz123', \OmniPHP\Http\Session::getSessionId($ctx));
        self::assertSame('Hello Book', $ctx->post('title'));

        $file = $ctx->files('book');
        self::assertIsArray($file);
        self::assertSame('demo.txt', $file['name']);
        self::assertSame('text/plain', $file['type']);
        self::assertSame('chapter 1', file_get_contents($file['tmp_name']));
    }
}
