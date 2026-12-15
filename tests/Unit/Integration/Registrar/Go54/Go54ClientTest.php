<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Go54;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;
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

    public function testTheApiCheckOnlyProbesFixedReads(): void
    {
        self::assertSame(['credits', 'tlds', 'tld_pricing', 'lookup'], $this->client()->operations());
        foreach (Go54Operation::probes() as $op) {
            [$method, , $action] = $op->spec();
            // GO-15: the lookup is the one POST, as go54's own module sends it; still a read.
            self::assertSame($op === Go54Operation::Lookup ? 'POST' : 'GET', $method);
            self::assertFalse($action->isWrite(), 'GO-10: the check only reads');
        }
        // PV-24: the registration calls are never probed.
        $this->expectException(\InvalidArgumentException::class);
        $this->client()->probe('register');
    }

    public function testOnlyRegisterRenewAndNameServersAreWritesAndAreRefusedWithWritesOff(): void
    {
        foreach (Go54Operation::cases() as $op) {
            [$method, , $action] = $op->spec();
            self::assertSame(in_array($op, [Go54Operation::Register, Go54Operation::Renew, Go54Operation::NameServers], true), $action->isWrite(), $op->value);
            // The lookup (GO-14) and the domain sync (PV-57) are POSTs (they send a form) but only read.
            self::assertSame(in_array($op, [Go54Operation::Register, Go54Operation::Renew, Go54Operation::NameServers, Go54Operation::Lookup, Go54Operation::DomainSync], true) ? 'POST' : 'GET', $method, $op->value);
        }
        try {
            $this->client()->call(Go54Operation::Register, null, ['domain' => 'example.com.ng']);
            self::fail('a write went out with writes disabled');
        } catch (RegistrarWritesDisabled) {
        }
        try {
            $this->client()->call(Go54Operation::Renew, null, ['domain' => 'example.com.ng', 'regperiod' => '1']);
            self::fail('a renewal went out with writes disabled (PV-195)');
        } catch (RegistrarWritesDisabled) {
        }
        try {
            $this->client()->call(Go54Operation::NameServers, 'example.com.ng', ['domain' => 'example.com.ng', 'nameservers[0]' => 'ns1.example.net']);
            self::fail('a name server change went out with writes disabled (PV-214)');
        } catch (RegistrarWritesDisabled) {
        }
        self::assertSame([], $this->transport->sent);
    }

    public function testADomainReachesThePathOnlyWhenItIsAValidName(): void
    {
        // PV-24, PV-T15.
        foreach (['../credits', 'example.com/x', 'Example.com', 'example', 'a.com?x=1', ''] as $bad) {
            try {
                $this->client()->call(Go54Operation::DomainSync, $bad, ['domain' => $bad]);
                self::fail($bad . ' reached a path');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        $this->transport->expect('POST', '/domains/example.com.ng/sync', 200, ['active' => true]);
        self::assertSame(200, $this->client()->call(Go54Operation::DomainSync, 'example.com.ng', ['domain' => 'example.com.ng'])->status);
        self::assertSame([], $this->transport->sent[0]['request']->query);
    }

    public function testThePriceCallIsAPlainGetWithNoParameter(): void
    {
        // go54's module sends parameters only on POST; `?domain=` on a GET was refused (9 Dec 2026).
        $this->transport->expect('GET', '/tlds/pricing', 200, ['tld' => '.com', 'registrationPrice' => 1.0]);
        self::assertSame('ok', $this->client()->probe('tld_pricing')->outcome);
        $request = $this->transport->sent[0]['request'];
        self::assertSame([], $request->query);
        self::assertNull($request->form);
        self::assertNull($request->json);
        self::assertSame(['username' => self::USER], $request->headers);
        $this->transport->assertScriptConsumed();
    }

    public function testTheLookupCheckAsksAboutTheFixedMadeUpNameOnly(): void
    {
        // GO-15: a fixed label and extension, never a customer's search; it passes the staging write guard.
        $this->transport->expectRaw('POST', '/domains/lookup', 200, '[{"sld":"paxofi-api-check","tld":".ng","status":"available"}]', ['Content-Type' => 'text/html']);
        $result = $this->client()->probe('lookup');
        self::assertSame('ok', $result->outcome);
        self::assertSame('lookup', $result->operation);
        $request = $this->transport->sent[0]['request'];
        self::assertSame([
            'searchTerm' => 'paxofi-api-check',
            'punyCodeSearchTerm' => 'paxofi-api-check',
            'isIdnDomain' => '0',
            'premiumEnabled' => '0',
            'isWhmcs' => '1',
            'tldsToInclude[0]' => '.ng',
        ], $request->form);
        self::assertSame([], $request->query);
        self::assertSame(['username' => self::USER], $request->headers);
        // Only the value-free shape is kept, never the name or status values.
        self::assertStringNotContainsString('paxofi-api-check', (string) $result->shape);
        self::assertStringNotContainsString('available', (string) $result->shape);
        $this->transport->assertScriptConsumed();
    }

    public function testARefusedLookupCheckIsRecordedAsUnauthorised(): void
    {
        // What staging showed on 12 Dec 2026 for the customer lookup.
        $this->transport->expect('POST', '/domains/lookup', 403, ['error' => 'Action is not allowed']);
        $result = $this->client()->probe('lookup');
        self::assertSame('unauthorised', $result->outcome);
        self::assertSame(403, $result->status);
        $this->transport->assertScriptConsumed();
    }

    public function testThePriceCallsPassTheStagingWriteGuard(): void
    {
        // RegistrarWriteGuard(false, ...) is staging: a write would be refused; these are price-list reads.
        $this->transport->expect('GET', '/tlds/pricing', 400, ['error' => 'x']);
        self::assertSame('provider_error', $this->client()->probe('tld_pricing')->outcome);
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
        $this->client()->probe('version');
    }

    /** @return array<string, mixed> one item in the shape the API check recorded (GO-11) */
    private static function price(string $tld, string $currency = 'NGN', string $register = '4500.00'): array
    {
        return [
            'tld' => $tld, 'registrationPrice' => $register, 'renewalPrice' => '5000.00', 'transferPrice' => '4500.00', 'graceFee' => '0.00',
            'graceDays' => 30, 'redemptionDays' => 30, 'redemptionFee' => '25000.00', 'currencyCode' => $currency, 'years' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10],
        ];
    }

    public function testThePriceFeedKeepsNairaItemsOnlyAndCountsTheRest(): void
    {
        // go54 labels its JSON text/html; the body is read whatever the label says.
        $body = json_encode([self::price('.com.ng'), self::price('.com.ng', 'USD', '3.00'), self::price('.ng'), self::price('.ng'), self::price('.org.ng', 'NGN', '0.00')], JSON_THROW_ON_ERROR);
        $this->transport->expectRaw('GET', '/tlds/pricing', 200, $body, ['Content-Type' => 'text/html; charset=UTF-8']);

        $list = $this->client()->fetchAll();

        self::assertSame('go54', $this->client()->provider());
        self::assertSame(['com.ng', 'ng'], array_values(array_map(static fn ($c): string => $c->tld->value, $list->items)));
        self::assertSame(['bad_price' => 1, 'duplicate' => 1, 'other_currency' => 1], $list->refused);
        self::assertSame(['ng:duplicate', 'org.ng:bad_price'], array_map(static fn ($s): string => $s->name . ':' . $s->reason, $list->skipped), 'another currency is expected, so it is counted but not listed');
        self::assertSame('live', $list->environment);
        $request = $this->transport->sent[0]['request'];
        self::assertSame([], $request->query);
        $this->transport->assertScriptConsumed();
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function failedFeeds(): iterable
    {
        yield 'refused key' => [401, '[]', 'unauthorised'];
        yield 'forbidden' => [403, '{"error":"Action is not allowed"}', 'unauthorised'];
        yield 'rate limited' => [429, '', 'rate_limited'];
        yield 'server error' => [502, '', 'provider_error'];
        yield 'error object' => [200, '{"error":"Invalid token"}', 'provider_error'];
        yield 'not json' => [200, '<html>maintenance</html>', 'malformed'];
        yield 'an object' => [200, '{"tlds":[]}', 'malformed'];
        yield 'no naira item' => [200, json_encode([self::price('.com', 'USD', '9.00')], JSON_THROW_ON_ERROR), 'malformed'];
        yield 'empty list' => [200, '[]', 'malformed'];
    }

    #[DataProvider('failedFeeds')]
    public function testAFailedPriceFetchStoresNothingAndSaysWhyInAFixedWord(int $status, string $body, string $reason): void
    {
        $this->transport->expectRaw('GET', '/tlds/pricing', $status, $body, ['Content-Type' => 'text/html']);
        try {
            $this->client()->fetchAll();
            self::fail('Expected the fetch to fail.');
        } catch (RegistrarUnavailable $e) {
            self::assertSame($reason, $e->reason);
            self::assertStringNotContainsString('Invalid token', $e->getMessage());
        }
    }

    public function testTooManyItemsFailTheFetch(): void
    {
        $this->transport->expectRaw('GET', '/tlds/pricing', 200, json_encode(array_fill(0, Go54Client::MAX_ITEMS + 1, self::price('.ng')), JSON_THROW_ON_ERROR));
        $this->expectExceptionObject(new RegistrarUnavailable('too_many_pages'));
        $this->client()->fetchAll();
    }

    public function testAPriceFetchWithoutAConnectionOrNetworkFailsCleanly(): void
    {
        try {
            $this->client('')->fetchAll();
            self::fail('Expected a refusal.');
        } catch (RegistrarUnavailable $e) {
            self::assertSame('credential_missing', $e->reason);
        }
        $this->transport->expectFailure('GET', '/tlds/pricing');
        $this->expectExceptionObject(new RegistrarUnavailable('transport'));
        $this->client()->fetchAll();
    }
}
