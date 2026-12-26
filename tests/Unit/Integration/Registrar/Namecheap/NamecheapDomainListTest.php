<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Namecheap;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapClient;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapDomainList;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapEnvironment;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/**
 * The domains in our Namecheap account (THREAT-MODEL-EXISTING-DOMAINS.md ED-1,
 * ED-4). The XML is the shape we expect; it has not been seen from the real
 * account yet (section 7).
 */
final class NamecheapDomainListTest extends TestCase
{
    private const string PATH = '/xml.response';

    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function lister(): NamecheapDomainList
    {
        $guard = new RegistrarWriteGuard(false, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-26T09:00:00Z')), new RecordingLogger()));
        $credentials = new StaticCredentialSource(['namecheap-production' => json_encode([
            'api_user' => 'paxofi', 'username' => 'paxofi', 'api_key' => str_repeat('a', 32), 'client_ip' => '8.8.4.4',
        ], JSON_THROW_ON_ERROR)]);

        return new NamecheapDomainList(new NamecheapClient($this->transport, $credentials, 'namecheap-production', NamecheapEnvironment::Live, $guard));
    }

    private static function ok(string $result): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="OK" xmlns="http://api.namecheap.com/xml.response"><Errors /><CommandResponse>' . $result . '</CommandResponse></ApiResponse>';
    }

    private static function error(string $number): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="ERROR" xmlns="http://api.namecheap.com/xml.response"><Errors><Error Number="' . $number . '">text</Error></Errors></ApiResponse>';
    }

    /** @param list<string> $names */
    private static function page(array $names, ?int $total, string $expired = 'false'): string
    {
        $items = '';
        foreach ($names as $name) {
            $items .= '<Domain ID="1" Name="' . $name . '" User="paxofi" Created="02/15/2025" Expires="02/15/2027" IsExpired="' . $expired . '" IsLocked="false" AutoRenew="false" />';
        }

        return self::ok('<DomainGetListResult>' . $items . '</DomainGetListResult>' . ($total === null ? '' : '<Paging><TotalItems>' . $total . '</TotalItems><CurrentPage>1</CurrentPage><PageSize>100</PageSize></Paging>'));
    }

    private function reason(\Closure $read): string
    {
        try {
            $read();
        } catch (RegistrarListFailed $e) {
            return $e->reason;
        }
        self::fail('the reply was accepted');
    }

    public function testEveryPageIsRead(): void
    {
        $this->transport
            ->expectRaw('POST', self::PATH, 200, self::page(array_map(static fn (int $n): string => "shop-{$n}.com", range(1, 100)), 101))
            ->expectRaw('POST', self::PATH, 200, self::page(['LAST.com'], 101, 'true'));

        $list = $this->lister()->listDomains();

        self::assertCount(101, $list->domains);
        self::assertSame(['last.com', false, '2027-02-15'], [$list->domains[100]->name, $list->domains[100]->active, $list->domains[100]->expiresAt?->format('Y-m-d')]);
        self::assertTrue($list->domains[0]->active);
        $this->transport->assertScriptConsumed();
    }

    public function testAShortOrOddReplyIsNeverAnEmptyList(): void
    {
        $list = fn (): mixed => $this->lister()->listDomains();
        $reasons = [];
        foreach ([[200, self::ok('')], [200, self::page(['one.com'], null)], [200, 'not xml'], [200, self::error('1011150')], [200, self::error('5050900')], [403, ''], [429, '']] as [$status, $body]) {
            $this->transport->expectRaw('POST', self::PATH, $status, $body);
            $reasons[] = $this->reason($list);
        }
        $this->transport->expectRaw('POST', self::PATH, 200, self::page(['one.com'], 2))->expectRaw('POST', self::PATH, 200, self::page([], 2));
        $reasons[] = $this->reason($list);
        self::assertSame(['registrar_error', 'registrar_error', 'registrar_error', 'registrar_unauthorised', 'registrar_error', 'registrar_unauthorised', 'rate_limited', 'list_incomplete'], $reasons);
    }

    public function testTheOwnerEmailIsTheRegistrantsAndNotThePrivacyServices(): void
    {
        $contacts = static fn (string $registrant, string $domain = 'shop.com'): string => self::ok(
            '<DomainContactsResult Domain="' . $domain . '" domainnameid="1">' . $registrant
            . '<Tech ReadOnly="false"><EmailAddress>tech@example.com</EmailAddress></Tech>'
            . '<WhoisGuardContact><Registrant ReadOnly="true"><EmailAddress>masked@privacy.example</EmailAddress></Registrant></WhoisGuardContact></DomainContactsResult>',
        );
        $this->transport
            ->expectRaw('POST', self::PATH, 200, $contacts('<Registrant ReadOnly="false"><FirstName>A</FirstName><EmailAddress>a.very.long.address.of.an.owner@example.com</EmailAddress></Registrant>'))
            ->expectRaw('POST', self::PATH, 200, $contacts(''));
        self::assertSame('a.very.long.address.of.an.owner@example.com', $this->lister()->ownerEmail('shop.com'));
        self::assertNull($this->lister()->ownerEmail('shop.com'), 'the privacy address is not the owner');

        $this->transport
            ->expectRaw('POST', self::PATH, 200, $contacts('', 'other.com'))
            ->expectRaw('POST', self::PATH, 200, self::error('1011150'))
            ->expectRaw('POST', self::PATH, 200, '<!DOCTYPE x><ApiResponse Status="OK"/>');
        $owner = fn (): mixed => $this->lister()->ownerEmail('shop.com');
        self::assertSame(['registrar_error', 'registrar_unauthorised', 'registrar_error'], [$this->reason($owner), $this->reason($owner), $this->reason($owner)]);
    }
}
