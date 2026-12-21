<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiEnvironment;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiRegistrar;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiRenewalReply;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/**
 * DomainNameAPI renewal, from its PHP client 4.0.9 and the OTE run of 14 Dec 2026
 * (THREAT-MODEL-PROVISIONING.md PV-152 to PV-157; PV-T92, PV-T93). The replies
 * below are the OTE replies, with the message text kept to show it is ignored.
 */
final class DomainNameApiRenewalTest extends TestCase
{
    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function registrar(bool $writes = true, bool $credential = true): DomainNameApiRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-14T09:00:00Z')), new RecordingLogger()));
        $credentials = new StaticCredentialSource($credential ? ['domainnameapi-production' => '{"reseller_id":"abc","api_key":"abcdefgh12"}'] : []);

        return new DomainNameApiRegistrar(new DomainNameApiClient($this->transport, $credentials, 'domainnameapi-production', DomainNameApiEnvironment::Live, $guard));
    }

    /** Our recorded expiry: OTE's registration date in UTC, rounded to our clock. */
    private static function request(string $domain = 'paxofi-test.com'): RenewalRequest
    {
        return new RenewalRequest($domain, 1, new \DateTimeImmutable('2027-12-14T13:07:00Z'));
    }

    /** @return array<string, mixed> */
    private static function error(string $code): array
    {
        return ['error' => ['code' => $code, 'message' => 'Text for jane@example.com', 'details' => 'x', 'data' => [], 'validationErrors' => null]];
    }

    public function testTheOteSuccessIsSentAndRead(): void
    {
        $this->transport->expect('POST', '/domains/renew', 200, [
            'success' => true, 'message' => 'Domain renewal successful', 'domainId' => '00000000-0000-4000-8000-0000000000aa',
            'status' => 'Active', 'expirationDate' => '2028-12-14T16:07:32+03:00',
        ]);

        $outcome = $this->registrar()->renew(self::request());

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame(['domainName' => 'paxofi-test.com', 'period' => 1], $this->transport->sent[0]['request']->json, 'PV-157: name and period only');
        self::assertTrue($this->registrar()->simulated() === false && $this->registrar()->provider() === 'domainnameapi');
    }

    public function testA2xxIsOnlyASuccessWithADateThatShowsTheRenewal(): void
    {
        $this->transport
            ->expect('POST', '/domains/renew', 200, ['success' => false, 'message' => 'Domain is not available', 'expirationDate' => null])
            ->expect('POST', '/domains/renew', 200, ['success' => true, 'expirationDate' => '2027-12-14T16:07:32+03:00'])
            ->expect('POST', '/domains/renew', 200, ['success' => true])
            ->expectRaw('POST', '/domains/renew', 200, '<html>ok</html>')
            ->expect('POST', '/domains/renew', 200, ['expirationDate' => '2028-12-14T16:07:32+03:00']);

        $refused = $this->registrar()->renew(self::request());
        self::assertSame([JobOutcome::FAILED, 'registrar_refused'], [$refused->result, $refused->code], 'PV-T92: success false is a refusal');
        for ($i = 0; $i < 4; $i++) {
            $outcome = $this->registrar()->renew(self::request());
            self::assertSame([JobOutcome::RETRY, 'renewal_unconfirmed', true], [$outcome->result, $outcome->code, $outcome->uncertain], "reply {$i}");
        }
    }

    public function testErrorCodesAreReadBeforeTheStatus(): void
    {
        $this->transport
            ->expect('POST', '/domains/renew', 403, self::error(DomainNameApiRenewalReply::RENEWED_RECENTLY))
            ->expect('POST', '/domains/renew', 404, self::error(DomainNameApiRenewalReply::DOMAIN_NOT_FOUND))
            ->expect('POST', '/domains/renew', 400, self::error(DomainNameApiRenewalReply::BALANCE_LOW))
            ->expect('POST', '/domains/renew', 400, ['error' => ['code' => null, 'message' => 'Validation failed.']])
            ->expect('POST', '/domains/renew', 403, ['error' => ['code' => 'Volo.Authorization:010001']])
            ->expect('POST', '/domains/renew', 401, null)
            ->expect('POST', '/domains/renew', 429, null)
            ->expectRaw('POST', '/domains/renew', 502, '<html><body>502 Bad Gateway</body></html>');

        $expected = [
            [JobOutcome::FAILED, 'registrar_refused', false],
            [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false],
            [JobOutcome::NEEDS_STAFF, 'registrar_balance_low', false],
            [JobOutcome::FAILED, 'registrar_refused', false],
            [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false],
            [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false],
            [JobOutcome::RETRY, 'rate_limited', false],
            [JobOutcome::RETRY, 'registrar_error', true],
        ];
        foreach ($expected as $i => $want) {
            $o = $this->registrar()->renew(self::request());
            self::assertSame($want, [$o->result, $o->code, $o->uncertain], "reply {$i}");
        }
    }

    public function testWritesOffOrNoCredentialSendNothing(): void
    {
        $off = $this->registrar(writes: false)->renew(self::request());
        $missing = $this->registrar(credential: false)->renew(self::request());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$off->result, $off->code]);
        self::assertSame([JobOutcome::NEEDS_STAFF, 'credential_missing'], [$missing->result, $missing->code]);
        self::assertSame([], $this->transport->sent);
    }

    public function testConfirmReadsTheInfoExpiryWithoutAnOffsetAsTurkeyTime(): void
    {
        $this->transport
            ->expect('GET', '/domains/info', 200, ['domainName' => 'paxofi-test.com', 'status' => 'Active', 'expirationDate' => '2028-12-14T16:07:32'], ['DomainName' => 'paxofi-test.com'])
            ->expect('GET', '/domains/info', 200, ['domainName' => 'paxofi-test.com', 'expirationDate' => '2027-12-14T16:07:30.8555836'])
            ->expect('GET', '/domains/info', 200, ['domainName' => 'other.com', 'expirationDate' => '2028-12-14T16:07:32'])
            ->expect('GET', '/domains/info', 404, self::error(DomainNameApiRenewalReply::DOMAIN_NOT_FOUND))
            ->expect('GET', '/domains/info', 403, null)
            ->expectRaw('GET', '/domains/info', 503, '');

        $expected = [
            [JobOutcome::SUCCEEDED, null],
            [JobOutcome::RETRY, 'renewal_unconfirmed'],
            [JobOutcome::RETRY, 'renewal_unconfirmed'],
            [JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar'],
            [JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'],
            [JobOutcome::RETRY, 'renewal_unconfirmed'],
        ];
        foreach ($expected as $i => $want) {
            $o = $this->registrar()->confirm(self::request());
            self::assertSame($want, [$o->result, $o->code], "reply {$i}");
        }
        foreach ($this->transport->sent as $sent) {
            self::assertSame('GET', $sent['request']->method, 'PV-145: confirm never renews');
        }
    }

    public function testOnlyTheKnownDateShapesAreRead(): void
    {
        $utc = static fn (?\DateTimeImmutable $d): ?string => $d?->format('Y-m-d\TH:i:s.u');

        self::assertSame('2028-12-14T13:07:32.000000', $utc(DomainNameApiRenewalReply::date('2028-12-14T16:07:32+03:00')));
        self::assertSame('2028-12-14T13:07:32.000000', $utc(DomainNameApiRenewalReply::date('2028-12-14T16:07:32')), 'PV-153: no offset is UTC+3');
        self::assertSame('2027-12-14T13:07:30.855583', $utc(DomainNameApiRenewalReply::date('2027-12-14T16:07:30.8555836')), 'seven digits are cut to six');
        self::assertSame('2028-12-14T16:07:32.000000', $utc(DomainNameApiRenewalReply::date('2028-12-14T16:07:32Z')));
        foreach (['', '2028-12-14', '2028-02-30T10:00:00', '0001-01-01T00:00:00x', '14/12/2028', 'tomorrow', '2028-12-14T25:00:00'] as $bad) {
            self::assertNull(DomainNameApiRenewalReply::date($bad), $bad);
        }
        self::assertNull(DomainNameApiRenewalReply::date(1797253649));
        self::assertNull(DomainNameApiRenewalReply::date(null));
    }

    public function testTheDailyReadKeepsTheExpiryAndSaysWhenTheDomainIsNotOurs(): void
    {
        // PV-302: the same read and checks as confirm; nothing is renewed.
        $this->transport
            ->expect('GET', '/domains/info', 200, ['domainName' => 'paxofi-test.com', 'expirationDate' => '2028-12-14T16:07:32'], ['DomainName' => 'paxofi-test.com'])
            ->expect('GET', '/domains/info', 404, self::error(DomainNameApiRenewalReply::DOMAIN_NOT_FOUND))
            ->expect('GET', '/domains/info', 200, ['domainName' => 'other.com', 'expirationDate' => '2028-12-14T16:07:32'])
            ->expect('GET', '/domains/info', 429, null)
            ->expect('GET', '/domains/info', 403, null);
        $expected = [
            ['found', '2028-12-14', null],
            ['not_at_registrar', null, null],
            ['unknown', null, 'registrar_error'],
            ['unknown', null, 'rate_limited'],
            ['unknown', null, 'registrar_unauthorised'],
        ];
        foreach ($expected as $i => $want) {
            self::assertSame($want, self::shown($this->registrar()->readDomain('paxofi-test.com', new \DateTimeImmutable('2027-12-14'))), "reply {$i}");
        }
        foreach ($this->transport->sent as $sent) {
            self::assertSame('GET', $sent['request']->method);
        }
    }

    /** @return array{string, ?string, ?string} */
    private static function shown(DomainReading $r): array
    {
        return [$r->outcome, $r->expiry?->format('Y-m-d'), $r->code];
    }
}
