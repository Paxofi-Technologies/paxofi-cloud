<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiEnvironment;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiRegistrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/** DomainNameAPI's privacy call, inferred from its PHP client (THREAT-MODEL-PROVISIONING.md PV-119, PV-120; PV-T79, R-26). */
final class DomainNameApiPrivacyTest extends TestCase
{
    private FakeProviderTransport $transport;
    private StaticCredentialSource $credentials;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->credentials = new StaticCredentialSource(['domainnameapi-production' => '{"reseller_id":"abc","api_key":"abcdefgh12"}']);
    }

    private function registrar(bool $writes = true): DomainNameApiRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-14T09:00:00Z')), new RecordingLogger()));

        return new DomainNameApiRegistrar(new DomainNameApiClient($this->transport, $this->credentials, 'domainnameapi-production', DomainNameApiEnvironment::Live, $guard));
    }

    public function testTheVendorClientsFieldsAreSentAndOnlyA2xxSucceeds(): void
    {
        $this->transport->expect('POST', '/domains/privacy', 200, ['success' => true])->expectRaw('POST', '/domains/privacy', 204, '');

        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private)->result);
        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Public)->result);

        self::assertSame(['domainName' => 'example.com', 'privacyStatus' => true], $this->transport->sent[0]['request']->json);
        self::assertSame(['domainName' => 'example.com', 'privacyStatus' => false], $this->transport->sent[1]['request']->json);
    }

    public function testA2xxThatSaysItFailedIsARefusalForStaff(): void
    {
        $this->transport->expect('POST', '/domains/privacy', 200, ['success' => false, 'error' => ['code' => 'X', 'message' => 'Insufficient balance for jane@example.com']]);
        $outcome = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private);

        self::assertSame([JobOutcome::NEEDS_STAFF, 'privacy_refused'], [$outcome->result, $outcome->code]);
    }

    public function testRefusalsLimitsAndWritesOff(): void
    {
        $this->transport->expect('POST', '/domains/privacy', 403, ['code' => 'forbidden'])
            ->expect('POST', '/domains/privacy', 429, null)
            ->expect('POST', '/domains/privacy', 502, null);

        self::assertSame('registrar_unauthorised', $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private)->code);
        self::assertSame('rate_limited', $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private)->code);
        self::assertSame('provider_error', $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private)->code);
        $sent = count($this->transport->sent);

        $off = $this->registrar(writes: false)->changePrivacy('example.com', WhoisPrivacy::Private);
        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$off->result, $off->code]);
        self::assertCount($sent, $this->transport->sent);
    }
}
