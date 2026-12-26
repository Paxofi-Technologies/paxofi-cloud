<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipCredential;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipOperation;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md SP-2, SP-12 / SP-T5, SP-T9. */
final class SpaceshipClientTest extends TestCase
{
    private const string API_KEY = 'ss-key-0a1b2c3d4e5f60718293'; // gitleaks:allow (fake test key)
    private const string API_SECRET = 'ss-secret-9f8e7d6c5b4a3210'; // gitleaks:allow (fake test secret)

    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function client(?string $stored = null): SpaceshipClient
    {
        $credentials = new StaticCredentialSource($stored === '' ? [] : ['spaceship-staging' => $stored ?? json_encode(['api_key' => self::API_KEY, 'api_secret' => self::API_SECRET], JSON_THROW_ON_ERROR)]);
        $trail = new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-10-25T06:00:00Z')), new RecordingLogger());

        return new SpaceshipClient($this->transport, $credentials, 'spaceship-staging', new RegistrarWriteGuard(false, $trail));
    }

    public function testTheSecretIsTheCredentialHeaderAndTheKeyIsBesideItNeverInTheUrl(): void
    {
        $this->transport->expect('GET', '/domains/a-test.com', 404);

        self::assertSame(404, $this->client()->call(SpaceshipOperation::DomainInfo, 'a-test.com')->status);

        $this->transport->assertScriptConsumed();
        $sent = $this->transport->sent[0];
        self::assertSame('https://spaceship.dev/api/v1', $sent['baseUrl']);
        self::assertSame(self::API_SECRET, $sent['secret'], 'SP-2: the secret is the endpoint credential');
        self::assertSame('spaceship-staging', $sent['credentialId']);
        self::assertSame(['X-API-Key' => self::API_KEY], $sent['request']->headers);
        self::assertSame('X-API-Secret: abc', SpaceshipClient::endpoint()->authorization('abc'));

        $url = SpaceshipClient::endpoint()->url($sent['request']->path, $sent['request']->query);
        self::assertStringNotContainsString(self::API_KEY, $url);
        self::assertStringNotContainsString(self::API_SECRET, $url);
        $debug = print_r($sent['request'], true);
        self::assertStringNotContainsString(self::API_KEY, $debug, 'SP-T5: header values are not in debug output');
    }

    public function testTransportFailureAndMissingOrBadCredential(): void
    {
        $this->transport->expectFailure('GET', '/domains/a-test.com');
        foreach ([[null, 'transport'], ['', 'credential_missing'], ['{"api_key":"short","api_secret":"x"}', 'credential_invalid'], ['not-json', 'credential_invalid']] as [$stored, $reason]) {
            try {
                $this->client($stored)->call(SpaceshipOperation::DomainInfo, 'a-test.com');
                self::fail('expected RegistrarUnavailable');
            } catch (RegistrarUnavailable $e) {
                self::assertSame($reason, $e->reason);
                self::assertStringNotContainsString(self::API_SECRET, $e->getMessage() . $e->getTraceAsString());
            }
        }
        self::assertCount(1, $this->transport->sent, 'no call is made without a usable credential');
    }

    public function testTheRetiredAvailabilityCheckIsGone(): void
    {
        // SP-12: the bulk availability call existed only for the retired price check. PV-121 adds the privacy call, PV-179 the renew call, PV-379 the check of one name, ED-1 the list and one contact, ED-25 its own renewal.
        self::assertSame(
            ['domain_pricing', 'domain_available', 'contact_save', 'domain_create', 'domain_info', 'tld_pricing', 'privacy_preference', 'domain_renew', 'domain_nameservers', 'domains_list', 'contact_info', 'domain_auto_renew'],
            array_map(static fn (SpaceshipOperation $o): string => $o->value, SpaceshipOperation::cases()),
        );
    }

    public function testTheCredentialIsRedactedAndCannotBeSerialised(): void
    {
        $credential = SpaceshipCredential::from(new ProviderCredential('spaceship-staging', json_encode(['api_key' => self::API_KEY, 'api_secret' => self::API_SECRET], JSON_THROW_ON_ERROR)));
        self::assertStringNotContainsString(self::API_KEY, print_r($credential, true));
        self::assertStringNotContainsString(self::API_SECRET, print_r($credential, true));
        $this->expectException(\LogicException::class);
        serialize($credential);
    }
}
