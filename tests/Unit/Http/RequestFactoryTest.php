<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use PaxofiCloud\Http\RequestFactory;
use PaxofiCloud\Http\RequestId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestFactoryTest extends TestCase
{
    public function testBuildsRequestFromServerGlobals(): void
    {
        $request = (new RequestFactory())->fromGlobals([
            'REQUEST_METHOD' => 'post',
            'REQUEST_URI' => '/v1/carts?x=1',
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_REQUEST_ID' => 'abcdef12-3456',
        ], ['x' => '1'], $this->stream('{"a":1}'));

        self::assertSame('POST', $request->method());
        self::assertSame('/v1/carts?x=1', $request->uri());
        self::assertSame('application/json', $request->header('accept'));
        self::assertSame('application/json', $request->header('content-type'));
        self::assertSame('abcdef12-3456', $request->header('x-request-id'));
        self::assertSame('{"a":1}', $request->body());
        self::assertSame(['x' => '1'], $request->query());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidRequestIds(): iterable
    {
        yield 'too short' => ['abc'];
        yield 'newline injection' => ["abcdefgh\r\nSet-Cookie: x=1"];
        yield 'spaces' => ['abcdefgh ijk'];
        yield 'too long' => [str_repeat('a', 65)];
        yield 'script' => ['<script>alert(1)</script>'];
    }

    #[DataProvider('invalidRequestIds')]
    public function testReplacesAnInvalidClientRequestIdWithAFreshOne(string $id): void
    {
        $request = (new RequestFactory())->fromGlobals(['HTTP_X_REQUEST_ID' => $id], []);

        self::assertMatchesRegularExpression('/^[a-f0-9]{8}(?:-[a-f0-9]{8}){3}$/', (string) $request->header('x-request-id'));
    }

    public function testAFreshRequestIdNeverHoldsADigitRunLongEnoughForACardNumber(): void
    {
        $seen = [];
        for ($i = 0; $i < 2000; $i++) {
            $id = (new RequestFactory())->fromGlobals([], [])->header('x-request-id');
            self::assertIsString($id);
            self::assertTrue(RequestId::isValid($id));
            self::assertDoesNotMatchRegularExpression('/\d{9}/', $id);
            $seen[$id] = true;
        }
        self::assertCount(2000, $seen, 'unique');
    }

    public function testFlagsOversizedBodyWithoutBufferingIt(): void
    {
        $request = (new RequestFactory(maxBodyBytes: 10))->fromGlobals(['REQUEST_METHOD' => 'POST'], [], $this->stream(str_repeat('x', 11)));

        self::assertSame('', $request->body());
        self::assertTrue($request->attributes()[RequestFactory::BODY_TOO_LARGE] ?? false);
    }

    public function testAcceptsBodyAtExactlyTheLimit(): void
    {
        $request = (new RequestFactory(maxBodyBytes: 10))->fromGlobals(['REQUEST_METHOD' => 'POST'], [], $this->stream(str_repeat('x', 10)));

        self::assertSame(str_repeat('x', 10), $request->body());
        self::assertArrayNotHasKey(RequestFactory::BODY_TOO_LARGE, $request->attributes());
    }

    public function testDropsNestedQueryArrays(): void
    {
        $request = (new RequestFactory())->fromGlobals([], [
            'q' => 'okafor',
            'tld' => ['ng', 'com.ng'],
            'filter' => ['a' => ['b' => 'c']],
            0 => 'numeric-key',
        ]);

        self::assertSame(['q' => 'okafor', 'tld' => ['ng', 'com.ng']], $request->query());
    }

    public function testCapturesAValidClientIpOnly(): void
    {
        $factory = new RequestFactory();

        self::assertSame('198.51.100.7', $factory->fromGlobals(['REMOTE_ADDR' => '198.51.100.7'], [])->attributes()[RequestFactory::CLIENT_IP]);
        self::assertSame('2001:db8::1', $factory->fromGlobals(['REMOTE_ADDR' => '2001:db8::1'], [])->attributes()[RequestFactory::CLIENT_IP]);
        self::assertSame('', $factory->fromGlobals(['REMOTE_ADDR' => '1.2.3.4, 5.6.7.8'], [])->attributes()[RequestFactory::CLIENT_IP]);
        self::assertSame('', $factory->fromGlobals([], [])->attributes()[RequestFactory::CLIENT_IP]);
    }

    /** @return resource */
    private function stream(string $content)
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }
}
