<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Domains\Contacts\DomainContact;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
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
use PaxofiCloud\Tests\Unit\Application\Domains\Contacts\DomainContactTest;
use PHPUnit\Framework\TestCase;

/**
 * DomainNameAPI's contact update, in the register call's shape (THREAT-MODEL-PROVISIONING.md
 * PV-325, PV-328; inferred, R-3: to be confirmed on OTE before production uses it, PV-333).
 */
final class DomainNameApiContactsTest extends TestCase
{
    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function registrar(bool $writes = true): DomainNameApiRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-21T09:00:00Z')), new RecordingLogger()));
        $credentials = new StaticCredentialSource(['domainnameapi-production' => '{"reseller_id":"abc","api_key":"abcdefgh12"}']);

        return new DomainNameApiRegistrar(new DomainNameApiClient($this->transport, $credentials, 'domainnameapi-production', DomainNameApiEnvironment::Live, $guard));
    }

    private static function registrant(): Registrant
    {
        return Registrant::fromContact(DomainContact::fromInput(DomainContactTest::valid())) ?? throw new \LogicException('invalid fixture');
    }

    public function testTheFourContactsAreSentAndA2xxSucceeds(): void
    {
        $this->transport->expectRaw('PUT', '/domains/contacts/update', 204, '');

        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar()->changeContacts('example.com', self::registrant())->result);
        $json = $this->transport->sent[0]['request']->json;
        self::assertIsArray($json);
        self::assertSame('example.com', $json['domainName'] ?? null);
        $contacts = $json['contacts'] ?? null;
        self::assertIsArray($contacts);
        self::assertSame(['Registrant', 'Admin', 'Tech', 'Billing'], array_column($contacts, 'contactType'), 'PV-17: one contact for all four');
        $first = $contacts[0] ?? null;
        self::assertIsArray($first);
        self::assertSame(['Ada', 'Obi', 'ada@example.ng', '12 Marina Road Floor 3', '101001', '234', '8012345678'], [
            $first['firstName'] ?? null, $first['lastName'] ?? null, $first['eMail'] ?? null, $first['address'] ?? null, $first['postalCode'] ?? null, $first['phoneCountryCode'] ?? null, $first['phone'] ?? null,
        ]);
    }

    public function testRefusalsAndFailures(): void
    {
        $cases = [
            [403, ['error' => ['code' => 'Dna.DomainService:Epp:10001']], JobOutcome::FAILED, 'contacts_refused'],
            [404, null, JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar'],
            [401, null, JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'],
            [400, ['error' => ['code' => 'Validation']], JobOutcome::NEEDS_STAFF, 'registrar_refused'],
            [200, ['success' => false], JobOutcome::NEEDS_STAFF, 'registrar_refused'],
            [429, null, JobOutcome::RETRY, 'rate_limited'],
            [502, null, JobOutcome::RETRY, 'provider_error'],
        ];
        foreach ($cases as [$status, $body, $result, $code]) {
            $this->transport->expect('PUT', '/domains/contacts/update', $status, $body);
            $outcome = $this->registrar()->changeContacts('example.com', self::registrant());
            self::assertSame([$result, $code], [$outcome->result, $outcome->code], (string) $status);
        }
    }

    public function testNothingIsSentWhileWritesAreOff(): void
    {
        $outcome = $this->registrar(false)->changeContacts('example.com', self::registrant());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->transport->sent, 'DR-4');
    }

    public function testTheSimulatorHasNamesForARefusalAndATimeout(): void
    {
        $simulator = new SimulatedRegistrar('domainnameapi', 'staging');

        self::assertSame(JobOutcome::SUCCEEDED, $simulator->changeContacts('example.com', self::registrant())->result);
        self::assertSame(JobOutcome::FAILED, $simulator->changeContacts(SimulatedRegistrar::CONTACT_REFUSED . 'a.com', self::registrant())->result);
        self::assertSame(JobOutcome::RETRY, $simulator->changeContacts(SimulatedRegistrar::TIMEOUT . 'a.com', self::registrant())->result);
    }
}
