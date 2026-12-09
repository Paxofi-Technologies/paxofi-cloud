<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Go54;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Integration\Registrar\Go54\Go54Client;
use PaxofiCloud\Integration\Registrar\Go54\Go54Operation;
use PaxofiCloud\Integration\Registrar\Go54\Go54Token;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md GO-2, GO-10 / GO-T1, GO-T9. */
final class Go54ClientTest extends TestCase
{
    // Built at runtime so the secret scanner never sees a key-shaped literal (fake value, see SECURITY-GATES.md).
    private const array KEY_PARTS = ['test', 'api', 'key', '0123456789'];
    private const string USER = 'reseller@example.test';

    private FakeProviderTransport $transport;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->now = new \DateTimeImmutable('2026-12-08 14:10:00', new \DateTimeZone('UTC'));
    }

    private static function key(): string
    {
        return implode('-', self::KEY_PARTS);
    }

    private function client(?string $stored = null): Go54Client
    {
        $clock = new FixedClock($this->now);
        $credentials = new StaticCredentialSource($stored === '' ? [] : ['go54-staging' => $stored ?? json_encode(['username' => self::USER, 'api_key' => self::key()], JSON_THROW_ON_ERROR)]);
        $trail = new AuditTrail(new InMemoryAuditLog(), $clock, new RecordingLogger());

        return new Go54Client($this->transport, $credentials, 'go54-staging', new RegistrarWriteGuard(false, $trail), $clock);
    }

    public function testEveryOperationIsAFixedRead(): void
    {
        self::assertSame(['credits', 'tlds', 'pricing_register', 'pricing_renew', 'pricing_transfer'], $this->client()->operations());
        foreach (Go54Operation::cases() as $op) {
            [$method, , $action] = $op->spec();
            self::assertSame('GET', $method, 'go54 documents every one as GET');
            self::assertFalse($action->isWrite(), 'GO-10: the check only reads');
        }
    }

    public function testPriceCallsGetWithOnlyAFixedMadeUpDomainInTheQuery(): void
    {
        // POST is 404 at go54; GET reached it, but refused `paxofi-price-check.com` (9 Dec 2026). Each call tries one hyphen-free form.
        $expected = ['register' => 'paxofipricecheck.com', 'renew' => 'com', 'transfer' => 'paxofipricecheck'];
        $i = 0;
        foreach ($expected as $type => $domain) {
            $this->transport->expect('GET', '/order/pricing/domains/' . $type, 200, ['price' => '1.00']);
            self::assertSame('ok', $this->client()->probe('pricing_' . $type)->outcome);
            $request = $this->transport->sent[$i++]['request'];
            self::assertSame(['domain' => $domain], $request->query);
            self::assertNull($request->form);
            self::assertNull($request->json);
            self::assertSame(['username' => self::USER], $request->headers);
        }
        $this->transport->assertScriptConsumed();
    }

    public function testThePriceCallsPassTheStagingWriteGuard(): void
    {
        // RegistrarWriteGuard(false, ...) is staging: a write would be refused; these are price-list reads.
        $this->transport->expect('GET', '/order/pricing/domains/renew', 400, ['error' => 'x']);
        self::assertSame('provider_error', $this->client()->probe('pricing_renew')->outcome);
        $this->transport->assertScriptConsumed();
    }

    public function testVersionIsNoLongerAnOperation(): void
    {
        // go54 answers /version with "Action is not allowed" for reseller connections.
        $this->expectException(\ValueError::class);
        $this->client()->probe('version');
    }

    public function testSendsTheHourlyTokenAndEmailButNeverTheKey(): void
    {
        $this->transport->expect('GET', '/billing/credits', 200, ['credits' => '1500.00', 'currency' => 'NGN']);

        $result = $this->client()->probe('credits');

        $this->transport->assertScriptConsumed();
        $sent = $this->transport->sent[0];
        self::assertSame(Go54Client::BASE_URL, $sent['baseUrl']);
        self::assertSame('go54-staging', $sent['credentialId']);
        self::assertSame(Go54Token::compute(self::USER, self::key(), $this->now), $sent['secret'], 'GO-2: the token is the endpoint credential');
        self::assertSame(['username' => self::USER], $sent['request']->headers);
        self::assertSame([], $sent['request']->query);
        self::assertNull($sent['request']->json);
        self::assertNull($sent['request']->form, 'the GET reads carry no body');
        self::assertStringNotContainsString(self::key(), (string) json_encode($sent['request']->headers));
        self::assertSame('token: abc', Go54Client::endpoint()->authorization('abc'));

        self::assertSame('credits', $result->operation);
        self::assertSame(200, $result->status);
        self::assertSame('ok', $result->outcome);
        self::assertSame('json', $result->content);
        self::assertSame('{credits:string,currency:string}', $result->shape);
        self::assertStringNotContainsString('1500', (string) $result->shape, 'GO-T9: no value is kept');
    }

    /** @return iterable<string, array{int, string, array<string, string>, string, string, ?string}> */
    public static function replies(): iterable
    {
        yield 'json ok' => [200, '[{"tld":".ng"}]', ['Content-Type' => 'application/json; charset=utf-8'], 'ok', 'json', 'list[1]<{tld:string}>'];
        yield 'html login page' => [200, '<html>Login</html>', ['Content-Type' => 'text/html; charset=UTF-8'], 'not_json', 'html', null];
        yield 'empty body' => [204, '', [], 'not_json', 'none', null];
        yield 'json labelled text' => [200, '{"a":1}', ['Content-Type' => 'text/plain'], 'ok', 'text', '{a:number}'];
        yield 'xml' => [200, '<a/>', ['Content-Type' => 'application/xml'], 'not_json', 'xml', null];
        yield 'other' => [200, 'x', ['Content-Type' => 'application/octet-stream'], 'not_json', 'other', null];
        yield 'unauthorised' => [401, '{"error":"Invalid token"}', ['Content-Type' => 'application/json'], 'unauthorised', 'json', '{error:string}'];
        yield 'forbidden' => [403, '', [], 'unauthorised', 'none', null];
        yield 'not found' => [404, '', [], 'not_found', 'none', null];
        yield 'method' => [405, '', [], 'method_not_allowed', 'none', null];
        yield 'rate limited' => [429, '', [], 'rate_limited', 'none', null];
        yield 'server error' => [500, 'oops', ['Content-Type' => 'text/plain'], 'provider_error', 'text', null];
        yield 'redirect' => [302, '', [], 'provider_error', 'none', null];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('replies')]
    public function testClassifiesEveryReply(int $status, string $body, array $headers, string $outcome, string $content, ?string $shape): void
    {
        $this->transport->expectRaw('GET', '/tlds', $status, $body, $headers);

        $result = $this->client()->probe('tlds');

        self::assertSame($status, $result->status);
        self::assertSame($outcome, $result->outcome);
        self::assertSame($content, $result->content);
        self::assertSame(strlen($body), $result->bytes);
        self::assertSame($shape, $result->shape);
    }

    public function testATransportFailureIsRecordedNotThrown(): void
    {
        $this->transport->expectFailure('GET', '/billing/credits');

        $result = $this->client()->probe('credits');

        self::assertSame([0, 'transport', 'none', 0, null], [$result->status, $result->outcome, $result->content, $result->bytes, $result->shape]);
    }

    public function testMissingOrBadCredentialStopsBeforeAnyCall(): void
    {
        foreach (['' => 'credential_missing', '{"username":"x"}' => 'credential_invalid', 'notjson' => 'credential_invalid'] as $stored => $reason) {
            try {
                $this->client((string) $stored)->probe('credits');
                self::fail('expected RegistrarUnavailable');
            } catch (RegistrarUnavailable $e) {
                self::assertSame($reason, $e->reason);
            }
        }
        self::assertSame([], $this->transport->sent);
    }

    public function testAnUnknownOperationIsRefused(): void
    {
        $this->expectException(\ValueError::class);
        $this->client()->probe('register');
    }
}
