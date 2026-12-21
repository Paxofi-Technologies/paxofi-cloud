<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Namecheap;

use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapClient;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapEnvironment;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapRegistrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/**
 * Namecheap renewal, from the renew and getInfo pages (THREAT-MODEL-PROVISIONING.md
 * §4.20, PV-158 to PV-164; PV-T94, PV-T95; R-35). The XML follows the pages' examples.
 */
final class NamecheapRenewalTest extends TestCase
{
    private const string API_KEY = 'nc0a1b2c3d4e5f60718293a4b5c6d7e8f'; // gitleaks:allow (fake test key)
    private const string PATH = '/xml.response';

    private FakeProviderTransport $transport;
    private StaticCredentialSource $credentials;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->credentials = new StaticCredentialSource(['namecheap-production' => json_encode([
            'api_user' => 'paxofi', 'username' => 'paxofi', 'api_key' => self::API_KEY, 'client_ip' => '8.8.4.4',
        ], JSON_THROW_ON_ERROR)]);
    }

    private function registrar(bool $writes = true): NamecheapRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-14T09:00:00Z')), new RecordingLogger()));

        return new NamecheapRegistrar(new NamecheapClient($this->transport, $this->credentials, 'namecheap-production', NamecheapEnvironment::Live, $guard));
    }

    private static function request(): RenewalRequest
    {
        return new RenewalRequest('example.com', 1, new \DateTimeImmutable('2027-04-30T00:00:00Z'));
    }

    private static function ok(string $result): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="OK" xmlns="http://api.namecheap.com/xml.response"><Errors /><Warnings />'
            . '<RequestedCommand>namecheap.domains.renew</RequestedCommand><CommandResponse Type="namecheap.domains.renew">' . $result
            . '</CommandResponse><Server>SERVER-NAME</Server><GMTTimeDifference>+5</GMTTimeDifference><ExecutionTime>0.1</ExecutionTime></ApiResponse>';
    }

    private static function renewed(string $domain = 'example.com', string $renew = 'true', string $expiry = '4/30/2028 11:31:13 AM'): string
    {
        return self::ok('<DomainRenewResult DomainName="' . $domain . '" DomainID="151378" Renew="' . $renew . '" OrderID="23569" TransactionID="25080" ChargedAmount="13.9100">'
            . '<DomainDetails><ExpiredDate>' . $expiry . '</ExpiredDate><NumYears>0</NumYears></DomainDetails></DomainRenewResult>');
    }

    private static function info(string $domain = 'example.com', string $owner = 'true', string $expiry = '04/30/2028'): string
    {
        return self::ok('<DomainGetInfoResult Status="Ok" ID="57582" DomainName="' . $domain . '" OwnerName="paxofi" IsOwner="' . $owner . '" IsPremium="false">'
            . '<DomainDetails><CreatedDate>04/30/2026</CreatedDate><ExpiredDate>' . $expiry . '</ExpiredDate></DomainDetails>'
            . '<Whoisguard Enabled="True"><ID>53536</ID><ExpiredDate>11/04/2015</ExpiredDate></Whoisguard></DomainGetInfoResult>');
    }

    private static function error(string ...$numbers): string
    {
        $errors = implode('', array_map(static fn (string $n): string => '<Error Number="' . $n . '">Text we never read</Error>', $numbers));

        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="ERROR" xmlns="http://api.namecheap.com/xml.response"><Errors>' . $errors . '</Errors></ApiResponse>';
    }

    /** @return array<string, string> */
    private function form(int $i): array
    {
        return $this->transport->sent[$i]['request']->form ?? [];
    }

    public function testARenewalSendsTheNameAndYearsOnlyAndNeedsItsOwnExpiry(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, self::renewed());

        $outcome = $this->registrar()->renew(self::request());

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame(['namecheap.domains.renew', 'example.com', '1'], [$this->form(0)['Command'] ?? null, $this->form(0)['DomainName'] ?? null, $this->form(0)['Years'] ?? null]);
        foreach (['PromotionCode', 'IsPremiumDomain', 'PremiumPrice'] as $never) {
            self::assertArrayNotHasKey($never, $this->form(0), 'PV-158');
        }
    }

    public function testAnOkReplyIsOnlyASuccessForOurDomainWithRenewTrueAndALaterDate(): void
    {
        foreach ([self::renewed('other.com'), self::renewed(renew: 'false'), self::renewed(expiry: '4/30/2027 11:31:13 AM'), self::renewed(expiry: '2028-04-30'), self::ok('')] as $i => $body) {
            $this->transport->expectRaw('POST', self::PATH, 200, $body);
            $o = $this->registrar()->renew(self::request());
            self::assertSame([JobOutcome::RETRY, 'renewal_unconfirmed', true], [$o->result, $o->code, $o->uncertain], "reply {$i}");
        }
    }

    public function testOnlyThePublishedPreOrderErrorsAreRefusals(): void
    {
        $cases = [
            [self::error('2020166'), JobOutcome::FAILED, 'registrar_refused', false],
            [self::error('2528166'), JobOutcome::FAILED, 'registrar_refused', false],
            [self::error('2015167', '2011280'), JobOutcome::FAILED, 'registrar_refused', false],
            [self::error('2016166'), JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar', false],
            [self::error('2033409'), JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false],
            [self::error('1011102'), JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false],
            // PV-T94: errors after the order, or unknown, are never refunded on their own.
            [self::error('3028166'), JobOutcome::RETRY, 'registrar_error', true],
            [self::error('4024167'), JobOutcome::RETRY, 'registrar_error', true],
            [self::error('2020166', '4023166'), JobOutcome::RETRY, 'registrar_error', true],
            [self::error('9999999'), JobOutcome::RETRY, 'registrar_error', true],
            [self::error('x'), JobOutcome::RETRY, 'registrar_error', true],
        ];
        foreach ($cases as $i => [$body, $result, $code, $uncertain]) {
            $this->transport->expectRaw('POST', self::PATH, 200, $body);
            $o = $this->registrar()->renew(self::request());
            self::assertSame([$result, $code, $uncertain], [$o->result, $o->code, $o->uncertain], "case {$i}");
        }
    }

    public function testHttpRefusalsAndWritesOff(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 403, '')
            ->expectRaw('POST', self::PATH, 429, '')
            ->expectRaw('POST', self::PATH, 502, '')
            ->expectRaw('POST', self::PATH, 200, '<html>not xml</html>');

        self::assertSame('registrar_unauthorised', $this->registrar()->renew(self::request())->code);
        self::assertSame([JobOutcome::RETRY, 'rate_limited', false], (fn ($o) => [$o->result, $o->code, $o->uncertain])($this->registrar()->renew(self::request())));
        self::assertSame([JobOutcome::RETRY, 'registrar_error', true], (fn ($o) => [$o->result, $o->code, $o->uncertain])($this->registrar()->renew(self::request())));
        self::assertSame([JobOutcome::RETRY, 'reply_unreadable', true], (fn ($o) => [$o->result, $o->code, $o->uncertain])($this->registrar()->renew(self::request())));
        $sent = count($this->transport->sent);

        $off = $this->registrar(writes: false)->renew(self::request());
        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$off->result, $off->code]);
        self::assertCount($sent, $this->transport->sent);
    }

    public function testConfirmReadsGetInfoAndNeverRenews(): void
    {
        $cases = [
            [self::info(), JobOutcome::SUCCEEDED, null],
            [self::info(expiry: '04/30/2027'), JobOutcome::RETRY, 'renewal_unconfirmed'],
            [self::info(expiry: '30/04/2028'), JobOutcome::RETRY, 'renewal_unconfirmed'],
            [self::info('other.com'), JobOutcome::RETRY, 'renewal_unconfirmed'],
            [self::info(owner: 'false'), JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar'],
            [self::error('4011103'), JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar'],
            [self::error('2030166'), JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar'],
            [self::error('5050900'), JobOutcome::RETRY, 'renewal_unconfirmed'],
        ];
        foreach ($cases as $i => [$body, $result, $code]) {
            $this->transport->expectRaw('POST', self::PATH, 200, $body);
            $o = $this->registrar()->confirm(self::request());
            self::assertSame([$result, $code], [$o->result, $o->code], "case {$i}");
            self::assertSame('namecheap.domains.getInfo', $this->form($i)['Command'] ?? null, 'PV-162: confirm never renews');
        }
        // A read: allowed even with writes off.
        $this->transport->expectRaw('POST', self::PATH, 200, self::info());
        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar(writes: false)->confirm(self::request())->result);
    }

    public function testOnlyTheUsDateShapesAreRead(): void
    {
        $at = static fn (?string $v): ?string => NamecheapRegistrar::expiredDate($v)?->format('Y-m-d H:i:s');

        self::assertSame('2021-04-30 11:31:13', $at('4/30/2021 11:31:13 AM'));
        self::assertSame('2021-04-30 23:31:13', $at('4/30/2021 11:31:13 PM'));
        self::assertSame('2021-04-30 00:05:00', $at('4/30/2021 12:05:00 AM'));
        self::assertSame('2013-06-05 00:00:00', $at('06/05/2013'));
        foreach (['', '30/04/2021', '2/30/2021', '2021-04-30', '4/30/2021 13:00:00 PM', '4/30/2021 11:31:13', '4/30/21', null] as $bad) {
            self::assertNull($at($bad), (string) $bad);
        }
    }

    public function testTheDailyReadKeepsTheExpiryAndSaysWhenTheDomainIsNotOurs(): void
    {
        // PV-302: the same read and checks as confirm, allowed with writes off.
        $cases = [
            [self::info(), ['found', '2028-04-30', null]],
            [self::info(owner: 'false'), ['not_at_registrar', null, null]],
            [self::error('2030166'), ['not_at_registrar', null, null]],
            [self::info('other.com'), ['unknown', null, 'registrar_error']],
            [self::error('5050900'), ['unknown', null, 'registrar_error']],
        ];
        foreach ($cases as $i => [$body, $want]) {
            $this->transport->expectRaw('POST', self::PATH, 200, $body);
            self::assertSame($want, self::shown($this->registrar(writes: false)->readDomain('example.com', new \DateTimeImmutable('2027-04-30'))), "case {$i}");
            self::assertSame('namecheap.domains.getInfo', $this->form($i)['Command'] ?? null);
        }
    }

    /** @return array{string, ?string, ?string} */
    private static function shown(DomainReading $r): array
    {
        return [$r->outcome, $r->expiry?->format('Y-m-d'), $r->code];
    }
}
