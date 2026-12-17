<?php

namespace Cesurapp\SwooleBundle\Tests\Runtime;

use Cesurapp\SwooleBundle\Runtime\SwooleServer\HttpServer;
use PHPUnit\Framework\TestCase;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HttpServerTest extends TestCase
{
    public function testEachCookieGoesOnLineOfItsOwn(): void
    {
        $sfResponse = new SymfonyResponse('ok');
        $sfResponse->headers->setCookie(Cookie::create('session', 'abc'));
        $sfResponse->headers->setCookie(Cookie::create('remember', 'xyz'));

        $headers = [];
        $response = $this->createStub(Response::class);
        $response->method('header')->willReturnCallback(static function (string $name, array|string $value) use (&$headers) {
            $headers[$name] = $value;

            return true;
        });

        // Only the conversion is under test: no server is bound.
        $server = new \ReflectionClass(HttpServer::class)->newInstanceWithoutConstructor();
        new \ReflectionMethod($server, 'toSwooleResponse')->invoke($server, $sfResponse, $response);

        $this->assertCount(2, $headers['set-cookie']);
        $this->assertStringStartsWith('session=abc;', $headers['set-cookie'][0]);
        $this->assertStringStartsWith('remember=xyz;', $headers['set-cookie'][1]);
    }

    /**
     * A stream goes out in pieces as it is written, so an export never sits whole in the worker, and no piece is empty.
     */
    public function testAStreamGoesOutAsItIsWritten(): void
    {
        $sfResponse = new StreamedResponse(static function () {
            echo str_repeat('a', 9000);
            echo str_repeat('b', 9000);
        });

        $writes = [];
        $response = $this->createStub(Response::class);
        $response->method('write')->willReturnCallback(static function (string $data) use (&$writes) {
            $writes[] = $data;

            return true;
        });

        // Only the conversion is under test: no server is bound.
        $server = new \ReflectionClass(HttpServer::class)->newInstanceWithoutConstructor();
        new \ReflectionMethod($server, 'toSwooleResponse')->invoke($server, $sfResponse, $response);

        $this->assertSame([str_repeat('a', 9000), str_repeat('b', 9000)], $writes);
    }

    /**
     * A piece the client no longer takes ends the stream there: the rest is never produced, and the refused piece
     * reaches nothing else, the worker's own output (its log) least of all.
     */
    public function testAStreamStopsWhenTheClientLeaves(): void
    {
        $produced = 0;
        $sfResponse = new StreamedResponse(static function () use (&$produced) {
            for ($i = 0; $i < 5; ++$i) {
                ++$produced;
                echo str_repeat('x', 9000);
            }
        });

        // The client takes the first piece, then is gone
        $writes = 0;
        $response = $this->createStub(Response::class);
        $response->method('write')->willReturnCallback(static function () use (&$writes) {
            return 1 === ++$writes;
        });

        // Only the conversion is under test: no server is bound.
        $server = new \ReflectionClass(HttpServer::class)->newInstanceWithoutConstructor();
        $level = ob_get_level();
        ob_start();
        new \ReflectionMethod($server, 'toSwooleResponse')->invoke($server, $sfResponse, $response);
        $output = ob_get_clean();

        $this->assertSame(2, $produced);
        $this->assertSame('', $output);
        $this->assertSame($level, ob_get_level());
    }

    public function testATlsListenerMarksTheRequestSecure(): void
    {
        $this->assertSame('https://api.test/x', $this->toSymfonyRequest(SWOOLE_SOCK_TCP | SWOOLE_SSL)->getUri());
        $this->assertSame('http://api.test/x', $this->toSymfonyRequest(SWOOLE_SOCK_TCP)->getUri());
    }

    private function toSymfonyRequest(int $sockType): SymfonyRequest
    {
        $request = Request::create();
        $request->parse("GET /x HTTP/1.1\r\nHost: api.test\r\n\r\n");

        // Only the conversion is under test: no server is bound.
        $server = new \ReflectionClass(HttpServer::class)->newInstanceWithoutConstructor();
        new \ReflectionProperty(HttpServer::class, 'options')->setValue($server, ['http' => ['sock_type' => $sockType]]);

        return new \ReflectionMethod($server, 'toSymfonyRequest')->invoke($server, $request);
    }
}
