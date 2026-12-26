<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarAction;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiEnvironment;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiOperation;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotClient;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotEnvironment;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotOperation;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipOperation;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapClient;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapEnvironment;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapOperation;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/**
 * DR-4 / DR-T1 coverage: with writes disabled (staging, Live key), every write
 * operation the adapter knows is refused before the credential is loaded or a
 * request is sent; and an operation's read/write class matches its HTTP verb.
 */
final class RegistrarWriteCoverageTest extends TestCase
{
    public function testEveryWriteOperationIsRefusedWithNoSideEffect(): void
    {
        $transport = new FakeProviderTransport();
        $credentials = new StaticCredentialSource(['domainnameapi-staging' => '{"reseller_id":"abc","api_key":"abcdefgh12"}']);
        $audit = new InMemoryAuditLog();
        $guard = new RegistrarWriteGuard(false, new AuditTrail($audit, new FixedClock(new \DateTimeImmutable('2026-10-24T06:00:00Z')), new RecordingLogger()));
        $client = new DomainNameApiClient($transport, $credentials, 'domainnameapi-staging', DomainNameApiEnvironment::Live, $guard);

        $writes = 0;
        foreach (DomainNameApiOperation::cases() as $operation) {
            if (!$operation->action()->isWrite()) {
                continue;
            }
            $writes++;
            [$method] = $operation->spec();
            try {
                $client->send($operation, [], in_array($method, ['GET', 'DELETE'], true) ? null : ['domainName' => 'example.com']);
                self::fail($operation->name . ' reached the network');
            } catch (RegistrarWritesDisabled) {
                self::addToAssertionCount(1);
            }
        }

        self::assertGreaterThanOrEqual(10, $writes);
        self::assertSame([], $transport->sent, 'no write request was sent');
        self::assertSame(0, $credentials->loads, 'the credential was never even loaded');
        self::assertCount($writes, $audit->events);
    }

    public function testOnlyTheKnownReadsUseNonGetVerbs(): void
    {
        foreach (DomainNameApiOperation::cases() as $operation) {
            [$method, $path, $action] = $operation->spec();
            if ($method !== 'GET' && !$action->isWrite()) {
                // The only non-GET read: availability search sends names in a POST body.
                self::assertSame(DomainNameApiOperation::BulkSearch, $operation, $path);
            }
            if ($method === 'GET') {
                self::assertFalse($action->isWrite(), $path . ' is a GET but classed as a write');
            }
        }
    }

    public function testNamecheapWritesAreRefusedBeforeTheCredentialAndReadsPass(): void
    {
        // PV-77, PV-T56, PV-133, PV-158, PV-212: domains.create, domains.renew, the whoisguard enable/disable and dns.setCustom are the only Namecheap writes.
        $writes = array_values(array_filter(NamecheapOperation::cases(), static fn (NamecheapOperation $o): bool => $o->action()->isWrite()));
        self::assertSame([NamecheapOperation::DomainsCreate, NamecheapOperation::DomainsRenew, NamecheapOperation::WhoisguardEnable, NamecheapOperation::WhoisguardDisable, NamecheapOperation::DnsSetCustom], $writes);
        self::assertSame(RegistrarAction::NameServers, NamecheapOperation::DnsSetCustom->action());
        self::assertSame(RegistrarAction::Register, NamecheapOperation::DomainsCreate->action());
        self::assertSame(RegistrarAction::Renew, NamecheapOperation::DomainsRenew->action());
        self::assertSame([RegistrarAction::Privacy, RegistrarAction::Privacy, RegistrarAction::DomainDetails], [NamecheapOperation::WhoisguardEnable->action(), NamecheapOperation::WhoisguardDisable->action(), NamecheapOperation::WhoisguardGetList->action()]);

        $credentials = new StaticCredentialSource(['namecheap-staging' => '{"api_user":"a","username":"a","api_key":"abcdefgh12","client_ip":"8.8.4.4"}']);
        $audit = new InMemoryAuditLog();
        $guard = new RegistrarWriteGuard(false, new AuditTrail($audit, new FixedClock(new \DateTimeImmutable('2026-10-24T06:00:00Z')), new RecordingLogger()));
        $transport = new FakeProviderTransport();
        $client = new NamecheapClient($transport, $credentials, 'namecheap-staging', NamecheapEnvironment::Live, $guard);
        try {
            $client->post(NamecheapOperation::DomainsCreate, ['DomainName' => 'example.com']);
            self::fail('a Namecheap write went out with writes disabled');
        } catch (RegistrarWritesDisabled) {
        }
        self::assertSame(0, $credentials->loads, 'the credential was never even loaded');
        self::assertSame([], $transport->sent);
        self::assertCount(1, $audit->events);

        // A read passes the guard even with writes disabled, and only then is the credential loaded.
        $transport->expectRaw('POST', '/xml.response', 200, '<?xml version="1.0"?><ApiResponse Status="OK"/>')
            ->expectRaw('POST', '/xml.response', 200, '<?xml version="1.0"?><ApiResponse Status="OK"/>');
        $client->send(NamecheapOperation::GetPricing, ['ProductType' => 'DOMAIN'], 'register');
        $client->post(NamecheapOperation::DomainsGetInfo, ['DomainName' => 'example.com']);
        self::assertSame(2, $credentials->loads);
    }

    public function testDynadotWritesAreRefusedBeforeTheCredentialAndReadsPass(): void
    {
        // PV-85, PV-T61, PV-128, PV-187, PV-204: register, set_privacy, renew and set_nameserver are the only Dynadot writes, and the only non-GET calls.
        $writes = array_values(array_filter(DynadotOperation::cases(), static fn (DynadotOperation $o): bool => $o->spec()[2]->isWrite()));
        self::assertSame([DynadotOperation::Register, DynadotOperation::Privacy, DynadotOperation::Renew, DynadotOperation::NameServers], $writes);
        self::assertSame(['POST', RegistrarAction::Register], [DynadotOperation::Register->spec()[0], DynadotOperation::Register->spec()[2]]);
        self::assertSame(['PUT', RegistrarAction::Privacy], [DynadotOperation::Privacy->spec()[0], DynadotOperation::Privacy->spec()[2]]);
        self::assertSame(['POST', RegistrarAction::Renew], [DynadotOperation::Renew->spec()[0], DynadotOperation::Renew->spec()[2]]);
        self::assertSame(['PUT', RegistrarAction::NameServers], [DynadotOperation::NameServers->spec()[0], DynadotOperation::NameServers->spec()[2]]);
        foreach (DynadotOperation::cases() as $operation) {
            if (!in_array($operation, $writes, true)) {
                self::assertSame('GET', $operation->spec()[0], $operation->value);
            }
        }

        $credentials = new StaticCredentialSource(['dynadot-staging' => '{"api_key":"abcdefgh12","api_secret":"secret-1234"}']);
        $audit = new InMemoryAuditLog();
        $guard = new RegistrarWriteGuard(false, new AuditTrail($audit, new FixedClock(new \DateTimeImmutable('2026-10-24T06:00:00Z')), new RecordingLogger()));
        $transport = new FakeProviderTransport();
        $client = new DynadotClient($transport, $credentials, 'dynadot-staging', DynadotEnvironment::Live, $guard, static function (int $ms): void {
        }, static fn (): string => '00000000-0000-4000-8000-000000000000');
        try {
            $client->call(DynadotOperation::Register, 'example.com', ['domain' => ['duration' => 1]]);
            self::fail('a Dynadot write went out with writes disabled');
        } catch (RegistrarWritesDisabled) {
        }
        try {
            $client->call(DynadotOperation::Privacy, 'example.com', ['privacy_level' => 'full']);
            self::fail('a Dynadot privacy change went out with writes disabled');
        } catch (RegistrarWritesDisabled) {
        }
        try {
            $client->call(DynadotOperation::Renew, 'example.com', ['duration' => 1, 'year' => 2027, 'currency' => 'usd', 'no_renew_if_late_renew_fee_needed' => true]);
            self::fail('a Dynadot renewal went out with writes disabled');
        } catch (RegistrarWritesDisabled) {
        }
        try {
            $client->call(DynadotOperation::NameServers, 'example.com', ['nameserver_list' => ['ns1.example.net', 'ns2.example.net']]);
            self::fail('a Dynadot name server change went out with writes disabled');
        } catch (RegistrarWritesDisabled) {
        }
        self::assertSame(0, $credentials->loads, 'the credential was never even loaded');
        self::assertSame([], $transport->sent);
        self::assertCount(4, $audit->events);

        // Reads pass the guard even with writes disabled, and only then is the credential loaded.
        $transport->expect('GET', '/domains/get_tld_price', 200, ['code' => 200, 'data' => ['currency' => 'USD', 'tld_price_list' => []]])
            ->expect('GET', '/domains/example.com', 404, ['code' => 404]);
        $client->send(DynadotOperation::TldPrice, ['currency' => 'usd']);
        $client->call(DynadotOperation::DomainInfo, 'example.com');
        self::assertSame(2, $credentials->loads);
    }

    public function testSpaceshipWritesAreRefusedBeforeTheCredentialAndReadsPass(): void
    {
        // PV-93, PV-T66: saving a contact, registering, (PV-120) changing privacy, (PV-179) renewing, (PV-206) setting name servers and (ED-25) turning its own renewal off are the only Spaceship writes.
        $writes = array_values(array_filter(SpaceshipOperation::cases(), static fn (SpaceshipOperation $o): bool => $o->spec()[2]->isWrite()));
        self::assertSame([SpaceshipOperation::ContactSave, SpaceshipOperation::DomainCreate, SpaceshipOperation::PrivacyPreference, SpaceshipOperation::DomainRenew, SpaceshipOperation::DomainNameservers, SpaceshipOperation::DomainAutoRenew], $writes);
        self::assertSame(
            [RegistrarAction::Contacts, RegistrarAction::Register, RegistrarAction::Privacy, RegistrarAction::Renew, RegistrarAction::NameServers, RegistrarAction::RenewalSetting],
            [SpaceshipOperation::ContactSave->spec()[2], SpaceshipOperation::DomainCreate->spec()[2], SpaceshipOperation::PrivacyPreference->spec()[2], SpaceshipOperation::DomainRenew->spec()[2], SpaceshipOperation::DomainNameservers->spec()[2], SpaceshipOperation::DomainAutoRenew->spec()[2]],
        );

        $credentials = new StaticCredentialSource(['spaceship-staging' => '{"api_key":"abcdefgh12","api_secret":"secret-1234"}']);
        $audit = new InMemoryAuditLog();
        $guard = new RegistrarWriteGuard(false, new AuditTrail($audit, new FixedClock(new \DateTimeImmutable('2026-10-25T06:00:00Z')), new RecordingLogger()));
        $transport = new FakeProviderTransport();
        $client = new SpaceshipClient($transport, $credentials, 'spaceship-staging', $guard);
        foreach ([
            [SpaceshipOperation::ContactSave, null, ['firstName' => 'A']],
            [SpaceshipOperation::DomainCreate, 'example.com', ['years' => 1]],
            [SpaceshipOperation::PrivacyPreference, 'example.com', ['privacyLevel' => 'public', 'userConsent' => true]],
            [SpaceshipOperation::DomainRenew, 'example.com', ['years' => 1, 'currentExpirationDate' => '2027-01-01T00:00:00.000Z']],
            [SpaceshipOperation::DomainNameservers, 'example.com', ['provider' => 'custom', 'hosts' => ['ns1.example.net', 'ns2.example.net']]],
            [SpaceshipOperation::DomainAutoRenew, 'example.com', ['isEnabled' => false]],
        ] as [$operation, $domain, $json]) {
            try {
                $client->call($operation, $domain, $json);
                self::fail('a Spaceship write went out with writes disabled: ' . $operation->value);
            } catch (RegistrarWritesDisabled) {
            }
        }
        self::assertSame(0, $credentials->loads, 'the credential was never even loaded');
        self::assertSame([], $transport->sent);
        self::assertCount(6, $audit->events);

        // Reads pass the guard even with writes disabled, and only then is the credential loaded.
        $transport->expect('GET', '/domains/example.com/pricing', 200, ['domain' => 'example.com', 'priceClass' => 'standard'])
            ->expect('GET', '/domains/example.com', 404);
        $client->call(SpaceshipOperation::DomainPricing, 'example.com');
        $client->call(SpaceshipOperation::DomainInfo, 'example.com');
        self::assertSame(2, $credentials->loads);
    }
}
