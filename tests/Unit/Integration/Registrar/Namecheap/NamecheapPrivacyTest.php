<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Namecheap;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapClient;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapEnvironment;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapRegistrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md §4.17, PV-132 to PV-139; PV-T83 to PV-T85. */
final class NamecheapPrivacyTest extends TestCase
{
    private const string API_KEY = 'nc0a1b2c3d4e5f60718293a4b5c6d7e8f'; // gitleaks:allow (fake test key)
    private const string PATH = '/xml.response';
    private const string OWNER = 'ada@example.ng';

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

    private static function ok(string $result): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="OK" xmlns="http://api.namecheap.com/xml.response"><Errors /><Warnings /><CommandResponse>'
            . $result . '</CommandResponse></ApiResponse>';
    }

    private static function error(string $number): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="ERROR" xmlns="http://api.namecheap.com/xml.response"><Errors><Error Number="'
            . $number . '">Some text we never read</Error></Errors></ApiResponse>';
    }

    /** @param array<int, string> $items ID => DomainName */
    private static function page(array $items, int $total, int $page = 1): string
    {
        $xml = '<WhoisguardGetListResult>';
        foreach ($items as $id => $domain) {
            $xml .= '<Whoisguard ID="' . $id . '" DomainName="' . $domain . '" Created="01/15/2026" Expires="01/15/2027" Status="unused" />';
        }

        return self::ok($xml . '</WhoisguardGetListResult><Paging><TotalItems>' . $total . '</TotalItems><CurrentPage>' . $page . '</CurrentPage><PageSize>100</PageSize></Paging>');
    }

    private static function enabled(string $domain = 'example.com', string $success = 'true'): string
    {
        return self::ok('<WhoisguardEnableResult DomainName="' . $domain . '" IsSuccess="' . $success . '" />');
    }

    private static function disabled(string $domain = 'example.com', string $success = 'true'): string
    {
        return self::ok('<WhoisguardDisableResult DomainName="' . $domain . '" IsSuccess="' . $success . '" />');
    }

    /** @return array<array-key, mixed> */
    private function form(int $i): array
    {
        return $this->transport->sent[$i]['request']->form ?? [];
    }

    public function testFindsTheSubscriptionByNameAndEnablesItForwardingToTheOwner(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, self::page(['4001' => 'other.com', '4002' => 'Example.COM', '4003' => 'example.com.ng'], 3));
        $this->transport->expectRaw('POST', self::PATH, 200, self::enabled());

        $outcome = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private, self::OWNER);

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame(['namecheap.whoisguard.getList', 'ALLOTED', '1', '100'], [$this->form(0)['Command'] ?? null, $this->form(0)['ListType'] ?? null, $this->form(0)['Page'] ?? null, $this->form(0)['PageSize'] ?? null]);
        // PV-133, PV-134, PV-T83, PV-T85: the exact domain's ID, and the owner's own email.
        self::assertSame(['namecheap.whoisguard.enable', '4002', self::OWNER], [$this->form(1)['Command'] ?? null, $this->form(1)['WhoisguardID'] ?? null, $this->form(1)['ForwardedToEmail'] ?? null]);
    }

    public function testDisablesWithoutAnyEmail(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, self::page(['4002' => 'example.com'], 1));
        $this->transport->expectRaw('POST', self::PATH, 200, self::disabled());

        $outcome = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Public, self::OWNER);

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame('namecheap.whoisguard.disable', $this->form(1)['Command'] ?? null);
        self::assertSame('4002', $this->form(1)['WhoisguardID'] ?? null);
        self::assertArrayNotHasKey('ForwardedToEmail', $this->form(1));
    }

    public function testReadsFurtherPagesUntilTheDomainOrTheTotal(): void
    {
        $first = [];
        for ($i = 1; $i <= 100; $i++) {
            $first[(string) (5000 + $i)] = 'd' . $i . '.com';
        }
        $this->transport->expectRaw('POST', self::PATH, 200, self::page($first, 150));
        $this->transport->expectRaw('POST', self::PATH, 200, self::page(['6001' => 'example.com'], 150, 2));
        $this->transport->expectRaw('POST', self::PATH, 200, self::enabled());

        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private, self::OWNER)->result);
        self::assertSame('2', $this->form(1)['Page'] ?? null);
        self::assertSame('6001', $this->form(2)['WhoisguardID'] ?? null);
    }

    public function testNoSubscriptionOrTwoOfThemStopForStaffWithoutAWrite(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, self::page(['4001' => 'other.com'], 1));
        $none = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private, self::OWNER);
        self::assertSame([JobOutcome::NEEDS_STAFF, 'privacy_not_present'], [$none->result, $none->code]);

        $this->transport->expectRaw('POST', self::PATH, 200, self::page(['4001' => 'example.com', '4009' => 'example.com'], 2));
        $two = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private, self::OWNER);
        self::assertSame([JobOutcome::NEEDS_STAFF, 'privacy_ambiguous'], [$two->result, $two->code], 'PV-T83: never a guess');

        self::assertCount(2, $this->transport->sent, 'only the two lists were read');
    }

    public function testStopsAfterTheLastPage(): void
    {
        for ($p = 1; $p <= NamecheapRegistrar::MAX_LIST_PAGES; $p++) {
            $items = [];
            for ($i = 1; $i <= 100; $i++) {
                $items[(string) ($p * 1000 + $i)] = 'p' . $p . 'd' . $i . '.com';
            }
            $this->transport->expectRaw('POST', self::PATH, 200, self::page($items, 999_999, $p));
        }

        $outcome = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private, self::OWNER);

        self::assertSame([JobOutcome::NEEDS_STAFF, 'privacy_lookup_too_large'], [$outcome->result, $outcome->code]);
        self::assertCount(NamecheapRegistrar::MAX_LIST_PAGES, $this->transport->sent);
    }

    public function testAlreadyInThatStateCountsOnlyAfterTheLookupFoundIt(): void
    {
        // PV-135, PV-T84: 2011331 after our own list named the domain is "already enabled".
        $this->transport->expectRaw('POST', self::PATH, 200, self::page(['4002' => 'example.com'], 1));
        $this->transport->expectRaw('POST', self::PATH, 200, self::error('2011331'));
        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private, self::OWNER)->result);
    }

    public function testRefusalsAndErrors(): void
    {
        $cases = [
            [self::error('2011369'), JobOutcome::NEEDS_STAFF, 'forward_email_unusable'],
            [self::error('1011102'), JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'],
            [self::error('5050900'), JobOutcome::RETRY, 'provider_error'],
            [self::enabled(success: 'false'), JobOutcome::NEEDS_STAFF, 'privacy_refused'],
            [self::enabled('other.com'), JobOutcome::RETRY, 'provider_error'],
            ['<html>maintenance</html>', JobOutcome::RETRY, 'provider_error'],
        ];
        foreach ($cases as [$body, $result, $code]) {
            $this->transport->expectRaw('POST', self::PATH, 200, self::page(['4002' => 'example.com'], 1));
            $this->transport->expectRaw('POST', self::PATH, 200, $body);
            $outcome = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private, self::OWNER);
            self::assertSame([$result, $code], [$outcome->result, $outcome->code], substr($body, 0, 120));
            self::assertFalse($outcome->uncertain);
        }

        $this->transport->expectRaw('POST', self::PATH, 429, '');
        self::assertSame('rate_limited', $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private, self::OWNER)->code);
        $this->transport->expectRaw('POST', self::PATH, 403, '');
        self::assertSame('registrar_unauthorised', $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private, self::OWNER)->code);
        $this->transport->expectRaw('POST', self::PATH, 200, self::error('1011150'));
        self::assertSame('registrar_unauthorised', $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private, self::OWNER)->code, 'a whitelist error on the list');
    }

    public function testAnUnusableOwnerEmailSendsNothing(): void
    {
        foreach ([null, 'not-an-email', str_repeat('a', 60) . '@example.ng'] as $email) {
            $outcome = $this->registrar()->changePrivacy('example.com', WhoisPrivacy::Private, $email);
            self::assertSame([JobOutcome::NEEDS_STAFF, 'forward_email_unusable'], [$outcome->result, $outcome->code]);
        }
        self::assertSame([], $this->transport->sent);
    }

    public function testWithWritesOffNoChangeIsSent(): void
    {
        $this->transport->expectRaw('POST', self::PATH, 200, self::page(['4002' => 'example.com'], 1));

        $outcome = $this->registrar(writes: false)->changePrivacy('example.com', WhoisPrivacy::Private, self::OWNER);

        self::assertSame([JobOutcome::NEEDS_STAFF, 'writes_disabled'], [$outcome->result, $outcome->code]);
        self::assertCount(1, $this->transport->sent, 'only the read went out (PV-133)');
    }
}
