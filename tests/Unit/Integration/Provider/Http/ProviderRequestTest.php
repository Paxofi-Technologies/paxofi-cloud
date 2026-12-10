<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Provider\Http;

use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** SEC-012 / threat model V-12: a request path can never redirect a call elsewhere. */
final class ProviderRequestTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function unsafePaths(): iterable
    {
        yield 'absolute URL' => ['https://evil.example/servers'];
        yield 'scheme-relative' => ['//evil.example/servers'];
        yield 'traversal' => ['/servers/../ssh_keys'];
        yield 'query smuggling' => ['/servers?label_selector=x'];
        yield 'fragment' => ['/servers#x'];
        yield 'encoded slash' => ['/servers/1%2F..'];
        yield 'relative' => ['servers'];
        yield 'empty' => [''];
        yield 'spaces' => ['/servers/1 2'];
    }

    #[DataProvider('unsafePaths')]
    public function testRejectsUnsafePaths(string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ProviderRequest::get($path);
    }

    public function testAcceptsPlainPaths(): void
    {
        self::assertSame('/servers/42/actions/poweron', ProviderRequest::post('/servers/42/actions/poweron', [])->path);
        self::assertSame('/instances/cb676a46-66fd-4dfb-b839-443f2e6c0b60', ProviderRequest::delete('/instances/cb676a46-66fd-4dfb-b839-443f2e6c0b60')->path);
        self::assertSame('/transaction/verify/PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6W', ProviderRequest::get('/transaction/verify/PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6W')->path);
    }

    public function testDottedSegmentsAreAllowedButNeverTraversal(): void
    {
        self::assertSame('/xml.response', ProviderRequest::postForm('/xml.response', ['Command' => 'x'])->path);

        foreach (['/.hidden', '/a/..', '/a..b/c', '/xml.'] as $path) {
            try {
                ProviderRequest::get($path);
                self::fail($path . ' accepted');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testFormBodiesAreValidatedRedactedAndNeverSerialised(): void
    {
        $request = ProviderRequest::postForm('/xml.response', ['ApiKey' => 'secret-value-123', 'Command' => 'namecheap.users.getPricing']);

        self::assertStringNotContainsString('secret-value-123', print_r($request, true));
        self::assertStringNotContainsString('secret-value-123', var_export($request->__debugInfo(), true));

        $this->expectException(\LogicException::class);
        serialize($request);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function badForms(): iterable
    {
        yield 'empty' => [[]];
        yield 'newline in value' => [['ApiKey' => "a\r\nX-Injected: 1"]];
        yield 'odd field name' => [['Api Key' => 'a']];
        yield 'too long' => [['ApiKey' => str_repeat('a', 1025)]];
        yield 'three bracket levels' => [['a[b][c][d]' => 'x']];
        yield 'odd bracket' => [['a[b c]' => 'x']];
        yield 'empty bracket' => [['a[]' => 'x']];
        yield 'unclosed bracket' => [['a[b' => 'x']];
    }

    public function testNestedFormNamesUpToTwoLevelsAreAccepted(): void
    {
        // go54 takes its contacts as nested form fields (PV-24).
        $request = ProviderRequest::postForm('/order/domains/register', ['domain' => 'a.ng', 'addons[idprotection]' => '0', 'contacts[registrant][firstname]' => 'Ada']);
        self::assertSame('Ada', $request->form['contacts[registrant][firstname]'] ?? null);
    }

    /** @param array<string, string> $form */
    #[DataProvider('badForms')]
    public function testBadFormsAreRefused(array $form): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ProviderRequest::postForm('/xml.response', $form);
    }

    public function testFormAndJsonAreExclusiveAndNeverOnGet(): void
    {
        foreach ([['POST', ['a' => 1]], ['GET', null]] as [$method, $json]) {
            try {
                new ProviderRequest($method, '/x', [], $json, [], ['a' => 'b']);
                self::fail($method . ' accepted a form');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testRejectsBodiesOnGetAndDelete(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProviderRequest('DELETE', '/servers/1', [], ['force' => true]);
    }

    public function testResponseJsonMustBeAnObject(): void
    {
        $this->expectException(MalformedProviderResponse::class);

        (new ProviderResponse(200, [], '[1,2,3]'))->json();
    }

    public function testResponseRejectsInvalidJson(): void
    {
        $this->expectException(MalformedProviderResponse::class);

        (new ProviderResponse(200, [], '<html>gateway</html>'))->json();
    }

    public function testResponseHeadersAreCaseInsensitive(): void
    {
        self::assertSame('1700000000', (new ProviderResponse(429, ['RateLimit-Reset' => '1700000000'], ''))->header('ratelimit-reset'));
    }

    /** DR-3 / DR-T6: the DomainNameAPI Reseller ID header is allowed, but only with a plain value. */
    public function testResellerHeaderIsAllowedWithAPlainValueOnly(): void
    {
        self::assertSame(['__reseller' => '7f3c2a10-1b2c-4d5e'], (new ProviderRequest('GET', '/products/tlds', [], null, ['__reseller' => '7f3c2a10-1b2c-4d5e']))->headers);

        foreach (["a\r\nX-Evil: 1", 'a b', ''] as $value) {
            try {
                new ProviderRequest('GET', '/products/tlds', [], null, ['__reseller' => $value]);
                self::fail('accepted an unsafe header value');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testGo54UsernameHeaderTakesAPlainEmailOnly(): void
    {
        self::assertSame(['username' => 'reseller@example.test'], ProviderRequest::get('/version')->headers + (new ProviderRequest('GET', '/version', [], null, ['username' => 'reseller@example.test']))->headers);

        foreach (["a@b.test\r\nX-Evil: 1", 'a b@example.test', 'reseller', ''] as $value) {
            try {
                new ProviderRequest('GET', '/version', [], null, ['username' => $value]);
                self::fail('accepted an unsafe username header');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
