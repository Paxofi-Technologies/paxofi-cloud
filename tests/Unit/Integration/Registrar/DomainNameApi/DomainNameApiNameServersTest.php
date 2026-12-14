<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiEnvironment;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiRegistrar;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedRegistrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/**
 * DomainNameAPI's name server call, from its PHP client 4.0.9 and replies seen
 * on OTE (THREAT-MODEL-PROVISIONING.md PV-171, PV-172; PV-T99, R-37).
 */
final class DomainNameApiNameServersTest extends TestCase
{
    private const array HOSTS = ['ns1.host.net', 'ns2.host.net'];

    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function registrar(bool $writes = true): DomainNameApiRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-14T09:00:00Z')), new RecordingLogger()));
        $credentials = new StaticCredentialSource(['domainnameapi-production' => '{"reseller_id":"abc","api_key":"abcdefgh12"}']);

        return new DomainNameApiRegistrar(new DomainNameApiClient($this->transport, $credentials, 'domainnameapi-production', DomainNameApiEnvironment::Live, $guard));
    }

    /** @param array<string, mixed>|null $body */
    private function outcome(int $status, ?array $body): JobOutcome
    {
        $this->transport->expect('PUT', '/domains/dns/name-server', $status, $body);

        return $this->registrar()->changeNameServers('example.com', self::HOSTS);
    }

    public function testOnlyTheNameAndHostsAreSentAndA204Succeeds(): void
    {
        $this->transport->expectRaw('PUT', '/domains/dns/name-server', 204, '');

        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar()->changeNameServers('example.com', self::HOSTS)->result);
        self::assertSame(['domainName' => 'example.com', 'nameServers' => self::HOSTS], $this->transport->sent[0]['request']->json);
    }

    public function testTheRegistrysRefusalIsAFailureForTheCustomerNotAKeyProblem(): void
    {
        // OTE: an unknown host is a 403 with an EPP code.
        $outcome = $this->outcome(403, ['error' => ['code' => 'Dna.DomainService:Epp:10001', 'message' => 'An error occurred in the EPP integration.', 'details' => "'NS2.HOST.NET' ns not found"]]);

        self::assertSame([JobOutcome::FAILED, 'nameservers_refused'], [$outcome->result, $outcome->code]);
    }

    public function testOtherAnswers(): void
    {
        $cases = [
            [404, ['error' => ['code' => 'Dna.DomainService:Domain:10007', 'message' => 'not found']], JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar'],
            [403, ['error' => ['code' => 'Dna.Auth:Forbidden']], JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'],
            [401, null, JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'],
            [400, ['error' => ['code' => 'Validation']], JobOutcome::NEEDS_STAFF, 'registrar_refused'],
            [200, ['success' => false], JobOutcome::NEEDS_STAFF, 'registrar_refused'],
            [429, null, JobOutcome::RETRY, 'rate_limited'],
            [502, null, JobOutcome::RETRY, 'provider_error'],
        ];
        foreach ($cases as [$status, $body, $result, $code]) {
            $outcome = $this->outcome($status, $body);
            self::assertSame([$result, $code], [$outcome->result, $outcome->code], (string) $status);
        }
    }

    public function testWithWritesOffNothingIsSent(): void
    {
        $outcome = $this->registrar(writes: false)->changeNameServers('example.com', self::HOSTS);

        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->transport->sent);
    }

    public function testTheSimulatorRefusesItsTestHostsOnly(): void
    {
        $simulator = new SimulatedRegistrar('domainnameapi', 'staging');

        self::assertSame(JobOutcome::SUCCEEDED, $simulator->changeNameServers('example.com', self::HOSTS)->result);
        self::assertSame('nameservers_refused', $simulator->changeNameServers('example.com', ['ns1.host.net', 'simulate-refused.host.net'])->code);
    }
}
