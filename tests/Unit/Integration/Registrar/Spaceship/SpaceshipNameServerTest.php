<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipRegistrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Spaceship `setDomainNameservers`, from its OpenAPI document
 * (THREAT-MODEL-PROVISIONING.md §4.25, PV-206 to PV-210; PV-T110, PV-T111;
 * R-41). Replies follow the document's schemas.
 */
final class SpaceshipNameServerTest extends TestCase
{
    private const string API_KEY = 'ssk0a1b2c3d4e5f60718293a4b5c6d7e8'; // gitleaks:allow (fake test key)
    private const string API_SECRET = 'sss9f8e7d6c5b4a39281706f5e4d3c2b1'; // gitleaks:allow (fake test secret)
    private const string PATH = '/domains/example.com/nameservers';
    private const array HOSTS = ['ns1.example.net', 'ns2.example.net'];

    private FakeProviderTransport $transport;
    private StaticCredentialSource $credentials;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->credentials = new StaticCredentialSource(['spaceship-production' => json_encode(['api_key' => self::API_KEY, 'api_secret' => self::API_SECRET], JSON_THROW_ON_ERROR)]);
    }

    private function registrar(bool $writes = true): SpaceshipRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-15T09:00:00Z')), new RecordingLogger()));

        return new SpaceshipRegistrar(new SpaceshipClient($this->transport, $this->credentials, 'spaceship-production', $guard));
    }

    public function testSendsCustomAndTheHostsOnlyAndSucceedsOn200(): void
    {
        $this->transport->expect('PUT', self::PATH, 200, ['provider' => 'custom', 'hosts' => self::HOSTS]);

        $outcome = $this->registrar()->changeNameServers('example.com', self::HOSTS);

        self::assertSame([JobOutcome::SUCCEEDED, null], [$outcome->result, $outcome->code]);
        self::assertSame(['provider' => 'custom', 'hosts' => self::HOSTS], $this->transport->sent[0]['request']->json, 'PV-206, PV-T111: never `basic`, nothing else');
        self::assertSame(self::API_SECRET, $this->transport->sent[0]['secret']);
        $this->transport->assertScriptConsumed();
    }

    /** @return iterable<string, array{int, array{string, string}}> */
    public static function answers(): iterable
    {
        yield 'a host rejected' => [422, [JobOutcome::FAILED, 'nameservers_refused']];
        yield 'invalid request' => [400, [JobOutcome::NEEDS_STAFF, 'registrar_refused']];
        yield 'unauthorised' => [401, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised']];
        yield 'scope missing' => [403, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised']];
        yield 'redirect' => [302, [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised']];
        yield 'not ours' => [404, [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar']];
        yield 'rate limited' => [429, [JobOutcome::RETRY, 'rate_limited']];
        yield 'server error' => [500, [JobOutcome::RETRY, 'provider_error']];
        yield 'conflict' => [409, [JobOutcome::RETRY, 'provider_error']];
    }

    /** @param array{string, string} $expected */
    #[DataProvider('answers')]
    public function testStatusesMapToFixedOutcomes(int $status, array $expected): void
    {
        $this->transport->expect('PUT', self::PATH, $status, ['detail' => 'text we never keep', 'data' => [['field' => 'hosts[0]', 'details' => 'never kept']]], null, ['spaceship-error-code' => 'business.something']);

        $outcome = $this->registrar()->changeNameServers('example.com', self::HOSTS);

        self::assertSame($expected, [$outcome->result, $outcome->code], 'PV-207, PV-T110');
        self::assertFalse($outcome->uncertain, 'PV-208: sending the same list again is harmless');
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
