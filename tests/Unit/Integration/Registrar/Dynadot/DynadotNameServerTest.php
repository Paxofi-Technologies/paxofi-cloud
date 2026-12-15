<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Dynadot;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotClient;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotEnvironment;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotRegistrar;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotSignature;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Dynadot `set_nameserver`, from its RESTful v2 document
 * (THREAT-MODEL-PROVISIONING.md §4.25, PV-204, PV-205, PV-208 to PV-210;
 * PV-T110, PV-T111; R-41). Replies follow the document's examples.
 */
final class DynadotNameServerTest extends TestCase
{
    private const string API_KEY = 'dy0a1b2c3d4e5f60718293a4b5c6d7e8f'; // gitleaks:allow (fake test key)
    private const string API_SECRET = 'dysecret-9f8e7d6c5b4a'; // gitleaks:allow (fake test secret)
    private const string REQUEST_ID = '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b';
    private const string PATH = '/domains/example.com/nameservers';
    private const array HOSTS = ['ns1.example.net', 'ns2.example.net', 'ns3.example.org'];

    private FakeProviderTransport $transport;
    private StaticCredentialSource $credentials;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->credentials = new StaticCredentialSource(['dynadot-production' => json_encode(['api_key' => self::API_KEY, 'api_secret' => self::API_SECRET], JSON_THROW_ON_ERROR)]);
    }

    private function registrar(bool $writes = true): DynadotRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-15T09:00:00Z')), new RecordingLogger()));

        return new DynadotRegistrar(new DynadotClient($this->transport, $this->credentials, 'dynadot-production', DynadotEnvironment::Live, $guard, static function (int $ms): void {
            self::fail('a name server call never waits inside the call');
        }, static fn (): string => self::REQUEST_ID));
    }

    public function testSendsOnlyTheHostsInOrderSignedAndSucceedsOnDynadotsOwn200(): void
    {
        $this->transport->expect('PUT', self::PATH, 200, ['code' => 200, 'message' => 'Success']);

        $outcome = $this->registrar()->changeNameServers('example.com', self::HOSTS);

        self::assertSame([JobOutcome::SUCCEEDED, null], [$outcome->result, $outcome->code]);
        $sent = $this->transport->sent[0];
        $request = $sent['request'];
        self::assertSame(['nameserver_list' => self::HOSTS], $request->json, 'PV-204, PV-T111');
        self::assertSame([self::API_KEY, 'dynadot-production'], [$sent['secret'], $sent['credentialId']]);
        self::assertSame(DynadotSignature::compute(self::API_KEY, self::API_SECRET, '/restful/v2' . self::PATH, self::REQUEST_ID, (string) $request->encodedJson()), $request->headers['X-Signature']);
        $this->transport->assertScriptConsumed();
    }

    /** @return iterable<string, array{int, mixed, array{string, string}}> */
    public static function answers(): iterable
    {
        yield 'unknown host' => [400, 400, [JobOutcome::FAILED, 'nameservers_refused']];
        yield 'refusal inside a 200' => [200, 400, [JobOutcome::FAILED, 'nameservers_refused']];
        yield 'refusal as digits' => [200, '400', [JobOutcome::FAILED, 'nameservers_refused']];
        yield 'key' => [401, 401, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised']];
        yield 'forbidden' => [403, 403, [JobOutcome::NEEDS_STAFF, 'registrar_refused']];
        yield 'not in the account' => [404, 404, [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar']];
        yield 'try again later' => [409, 409, [JobOutcome::RETRY, 'provider_error']];
        yield 'rate limited' => [429, 429, [JobOutcome::RETRY, 'rate_limited']];
        yield 'internal error' => [500, 500, [JobOutcome::RETRY, 'provider_error']];
        yield 'server error under a 200 code' => [500, 200, [JobOutcome::RETRY, 'provider_error']];
        yield 'odd code' => [200, 9999, [JobOutcome::RETRY, 'provider_error']];
    }

    /** @param array{string, string} $expected */
    #[DataProvider('answers')]
    public function testDynadotsCodesMapToFixedOutcomes(int $http, mixed $code, array $expected): void
    {
        $this->transport->expect('PUT', self::PATH, $http, ['code' => $code, 'message' => 'text we never keep', 'error' => ['description' => 'never kept']]);

        $outcome = $this->registrar()->changeNameServers('example.com', self::HOSTS);

        self::assertSame($expected, [$outcome->result, $outcome->code], 'PV-205, PV-T110');
        self::assertFalse($outcome->uncertain, 'PV-208: sending the same list again is harmless');
    }

    public function testARedirectIsUnauthorised(): void
    {
        $this->transport->expect('PUT', self::PATH, 302, ['code' => 200]);

        self::assertSame('registrar_unauthorised', $this->registrar()->changeNameServers('example.com', self::HOSTS)->code);
    }

    public function testAnUnreadableReplyIsNeverASuccess(): void
    {
        $this->transport->expectRaw('PUT', self::PATH, 200, '<html>maintenance</html>');
        $this->transport->expectRaw('PUT', self::PATH, 200, '');

        foreach ([1, 2] as $_) {
            $outcome = $this->registrar()->changeNameServers('example.com', self::HOSTS);
            self::assertSame([JobOutcome::RETRY, 'provider_error'], [$outcome->result, $outcome->code]);
        }
    }

    public function testATransportFailureIsRetried(): void
    {
        $this->transport->expectFailure('PUT', self::PATH);

        $outcome = $this->registrar()->changeNameServers('example.com', self::HOSTS);

        self::assertSame([JobOutcome::RETRY, 'transport'], [$outcome->result, $outcome->code]);
    }

    public function testWithWritesOffNothingIsSent(): void
    {
        $outcome = $this->registrar(writes: false)->changeNameServers('example.com', self::HOSTS);

        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->transport->sent);
        self::assertSame(0, $this->credentials->loads);
    }

    public function testAMissingCredentialStopsForStaff(): void
    {
        $this->credentials = new StaticCredentialSource([]);

        $outcome = $this->registrar()->changeNameServers('example.com', self::HOSTS);

        self::assertSame([JobOutcome::NEEDS_STAFF, 'credential_missing'], [$outcome->result, $outcome->code], 'PV-209');
        self::assertSame([], $this->transport->sent);
    }
}
