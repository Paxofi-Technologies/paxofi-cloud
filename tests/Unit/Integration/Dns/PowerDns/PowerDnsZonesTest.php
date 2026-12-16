<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Dns\PowerDns;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Domains\Dns\DnsWriteGuard;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Dns\PowerDns\PowerDnsZones;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** ADR-003 rules 2, 5, 6 and 10; domain management DM-1, DM-14 and DM-17. */
final class PowerDnsZonesTest extends TestCase
{
    private const string BASE = 'https://pdns-api.internal.example.com/api/v1';
    private const string KEY = 'pdns-key-0123456789';
    private const string ZONES = '/servers/localhost/zones';

    private FakeProviderTransport $transport;
    private InMemoryAuditLog $audit;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->audit = new InMemoryAuditLog();
    }

    private function zones(bool $writes = true, bool $credential = true): PowerDnsZones
    {
        $guard = new DnsWriteGuard($writes, new AuditTrail($this->audit, new FixedClock(new \DateTimeImmutable('2026-12-15T10:00:00Z')), new RecordingLogger()));

        return new PowerDnsZones(
            $this->transport,
            PowerDnsZones::endpoint(self::BASE),
            new StaticCredentialSource($credential ? ['powerdns-prod' => self::KEY] : []),
            'powerdns-prod',
            $guard,
        );
    }

    /** @return array<array-key, mixed> */
    private function body(int $call = 0): array
    {
        $json = $this->transport->sent[$call]['request']->json;
        self::assertIsArray($json);

        return $json;
    }

    public function testItIsTheRealProviderOnThePrivateNetworkWithItsOwnKeyHeader(): void
    {
        $zones = $this->zones();
        self::assertSame('powerdns', $zones->provider());
        self::assertFalse($zones->simulated());

        $endpoint = PowerDnsZones::endpoint(self::BASE, '/etc/paxoficloud/pdns-ca.pem');
        self::assertTrue($endpoint->privateNetwork);
        self::assertSame('/etc/paxoficloud/pdns-ca.pem', $endpoint->caFile);
        self::assertSame('X-API-Key', $endpoint->authHeader);
        self::assertSame('', $endpoint->authScheme);
    }

    public function testItRefusesAnEndpointOnThePublicInternet(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PowerDnsZones($this->transport, new ProviderEndpoint(self::BASE, 'X-API-Key', ''), new StaticCredentialSource([]), 'powerdns-prod', new DnsWriteGuard(true, new AuditTrail($this->audit, new FixedClock(new \DateTimeImmutable()), new RecordingLogger())));
    }

    public function testCreatingAZoneSendsOurNameServersAndTreatsAnExistingZoneAsDone(): void
    {
        $this->transport->expect('POST', self::ZONES, 201, ['id' => 'example.com.'])->expect('POST', self::ZONES, 409, ['error' => 'Conflict']);

        $first = $this->zones()->createZone('example.com');
        $second = $this->zones()->createZone('example.com');
        self::assertSame([JobOutcome::SUCCEEDED, JobOutcome::SUCCEEDED], [$first->result, $second->result]);

        $this->transport->assertScriptConsumed();
        self::assertSame([
            'name' => 'example.com.',
            'kind' => 'Master',
            'nameservers' => ['ns1.paxoficloud.com.', 'ns2.paxoficloud.com.', 'ns3.paxoficloud.com.'],
            'soa_edit_api' => 'DEFAULT',
        ], $this->body());
        self::assertSame(self::BASE, $this->transport->sent[0]['baseUrl']);
        self::assertSame('powerdns-prod', $this->transport->sent[0]['credentialId']);
        self::assertSame(self::KEY, $this->transport->sent[0]['secret']);
    }

    public function testARecordSetIsReplacedAsStructuredRecordsWithAbsoluteNames(): void
    {
        $this->transport->expect('PATCH', self::ZONES . '/example.com', 204)->expect('PATCH', self::ZONES . '/example.com', 204);

        $mx = [DnsRecord::stored('@', 'MX', 3600, '10 mail.example.com'), DnsRecord::stored('@', 'MX', 3600, '20 backup.example.net')];
        self::assertSame(JobOutcome::SUCCEEDED, $this->zones()->replaceRecordSet('example.com', '@', RecordType::MX, $mx)->result);
        $txt = [DnsRecord::stored('_dmarc', 'TXT', 300, 'v=DMARC1; p="none"')];
        self::assertSame(JobOutcome::SUCCEEDED, $this->zones()->replaceRecordSet('example.com', '_dmarc', RecordType::TXT, $txt)->result);

        self::assertSame(['rrsets' => [[
            'name' => 'example.com.',
            'type' => 'MX',
            'ttl' => 3600,
            'changetype' => 'REPLACE',
            'records' => [
                ['content' => '10 mail.example.com.', 'disabled' => false],
                ['content' => '20 backup.example.net.', 'disabled' => false],
            ],
        ]]], $this->body(0));
        self::assertSame(['rrsets' => [[
            'name' => '_dmarc.example.com.',
            'type' => 'TXT',
            'ttl' => 300,
            'changetype' => 'REPLACE',
            'records' => [['content' => '"v=DMARC1; p=\"none\""', 'disabled' => false]],
        ]]], $this->body(1));
    }

    public function testAnEmptyRecordSetIsDeleted(): void
    {
        $this->transport->expect('PATCH', self::ZONES . '/example.com', 204);

        self::assertSame(JobOutcome::SUCCEEDED, $this->zones()->replaceRecordSet('example.com', 'www', RecordType::A, [])->result);

        self::assertSame(['rrsets' => [['name' => 'www.example.com.', 'type' => 'A', 'changetype' => 'DELETE']]], $this->body());
    }

    public function testAMissingZoneIsRetriedSoTheNextAttemptCreatesItFirst(): void
    {
        $this->transport->expect('PATCH', self::ZONES . '/example.com', 404, ['error' => 'Not Found']);

        $outcome = $this->zones()->replaceRecordSet('example.com', 'www', RecordType::A, [DnsRecord::stored('www', 'A', 3600, '192.0.2.1')]);

        self::assertSame([JobOutcome::RETRY, 'zone_missing'], [$outcome->result, $outcome->code]);
    }

    public function testDeletingAZoneThatIsAlreadyGoneSucceeds(): void
    {
        $this->transport->expect('DELETE', self::ZONES . '/example.com', 204)->expect('DELETE', self::ZONES . '/example.com', 404);

        $first = $this->zones()->deleteZone('example.com');
        $second = $this->zones()->deleteZone('example.com');
        self::assertSame([JobOutcome::SUCCEEDED, JobOutcome::SUCCEEDED], [$first->result, $second->result]);
        $this->transport->assertScriptConsumed();
    }

    public function testWithWritesOffNothingIsSentAndEachRefusalIsAudited(): void
    {
        $zones = $this->zones(writes: false);

        foreach ([
            $zones->createZone('example.com'),
            $zones->replaceRecordSet('example.com', 'www', RecordType::A, [DnsRecord::stored('www', 'A', 3600, '192.0.2.1')]),
            $zones->deleteZone('example.com'),
        ] as $outcome) {
            self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$outcome->result, $outcome->code]);
        }

        self::assertSame([], $this->transport->sent);
        self::assertSame(['dns.write_refused', 'dns.write_refused', 'dns.write_refused'], $this->audit->types());
    }

    public function testAMissingKeyStopsBeforeAnyCall(): void
    {
        $outcome = $this->zones(credential: false)->createZone('example.com');

        self::assertSame([JobOutcome::NEEDS_STAFF, 'credential_missing'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->transport->sent);
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function answers(): iterable
    {
        yield 'key refused' => [401, JobOutcome::NEEDS_STAFF, 'credential_invalid'];
        yield 'key not allowed' => [403, JobOutcome::NEEDS_STAFF, 'credential_invalid'];
        yield 'records refused' => [422, JobOutcome::FAILED, 'dns_refused'];
        yield 'bad request' => [400, JobOutcome::FAILED, 'dns_refused'];
        yield 'too many requests' => [429, JobOutcome::RETRY, 'rate_limited'];
        yield 'server error' => [500, JobOutcome::RETRY, 'provider_error'];
        yield 'unavailable' => [503, JobOutcome::RETRY, 'provider_error'];
        yield 'something else' => [302, JobOutcome::NEEDS_STAFF, 'unexpected_status'];
    }

    #[DataProvider('answers')]
    public function testEveryOtherAnswerBecomesAFixedCode(int $status, string $result, string $code): void
    {
        $this->transport->expectRaw('PATCH', self::ZONES . '/example.com', $status, '{"error":"secret detail from the server"}');

        $outcome = $this->zones()->replaceRecordSet('example.com', 'www', RecordType::A, [DnsRecord::stored('www', 'A', 3600, '192.0.2.1')]);

        self::assertSame([$result, $code], [$outcome->result, $outcome->code]);
    }

    public function testANetworkFailureIsRetried(): void
    {
        $this->transport->expectFailure('POST', self::ZONES);

        $outcome = $this->zones()->createZone('example.com');

        self::assertSame([JobOutcome::RETRY, 'transport'], [$outcome->result, $outcome->code]);
    }

    public function testMalformedZonesAndMixedRecordSetsAreNeverSent(): void
    {
        $zones = $this->zones();
        foreach (['', 'Example.com', 'example.com.', 'example..com', '../localhost', 'example.com/rrsets', "example.com\n"] as $zone) {
            self::assertSame('zone_invalid', $zones->createZone($zone)->code, $zone);
            self::assertSame('zone_invalid', $zones->deleteZone($zone)->code, $zone);
            self::assertSame('zone_invalid', $zones->replaceRecordSet($zone, 'www', RecordType::A, [])->code, $zone);
        }
        $a = DnsRecord::stored('www', 'A', 3600, '192.0.2.1');
        self::assertSame('record_set_mismatch', $zones->replaceRecordSet('example.com', 'mail', RecordType::A, [$a])->code);
        self::assertSame('record_set_mismatch', $zones->replaceRecordSet('example.com', 'www', RecordType::AAAA, [$a])->code);
        self::assertSame('record_set_mismatch', $zones->replaceRecordSet('example.com', 'www', RecordType::A, [$a, DnsRecord::stored('www', 'A', 300, '192.0.2.2')])->code);
        self::assertSame('record_set_mismatch', $zones->replaceRecordSet('example.com', 'www example', RecordType::A, [])->code);

        self::assertSame([], $this->transport->sent);
    }
}
