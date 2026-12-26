<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomain;
use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiDomainList;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiEnvironment;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The domains in our DomainNameAPI account, in the shape OTE answered on 26 Dec 2026 (THREAT-MODEL-EXISTING-DOMAINS.md ED-1, ED-4; E-06). */
final class DomainNameApiDomainListTest extends TestCase
{
    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function lister(bool $credential = true): DomainNameApiDomainList
    {
        $guard = new RegistrarWriteGuard(false, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-26T09:00:00Z')), new RecordingLogger()));
        $credentials = new StaticCredentialSource($credential ? ['domainnameapi-production' => '{"reseller_id":"abc","api_key":"abcdefgh12"}'] : []);

        return new DomainNameApiDomainList(new DomainNameApiClient($this->transport, $credentials, 'domainnameapi-production', DomainNameApiEnvironment::Live, $guard));
    }

    /** @return array<string, mixed> */
    private static function item(string $name, int $status = 0): array
    {
        return ['domainName' => $name, 'status' => $status, 'startDate' => '2025-05-01T10:00:00.1234567', 'expirationDate' => '2027-05-01T10:00:00', 'contacts' => ['Registrant' => 'D-1']];
    }

    private function failure(DomainNameApiDomainList $lister): string
    {
        try {
            $lister->listDomains();
        } catch (RegistrarListFailed $e) {
            return $e->reason;
        }
        self::fail('the list was accepted');
    }

    public function testTheRegistrarsOwnRenewalIsRead(): void
    {
        // ED-24, as OTE answers it.
        $items = array_map(static fn (string $mode): array => ['renewalMode' => $mode] + self::item(strtolower($mode) . '.com'), ['AutoRenew', 'AutoExpire', 'NewWord']);
        $this->transport->expect('GET', '/domains', 200, ['totalCount' => 3, 'items' => $items]);

        self::assertSame([true, false, null], array_map(static fn (RegistrarDomain $d): ?bool => $d->renewsItself, $this->lister()->listDomains()->domains));
    }

    public function testEveryPageIsRead(): void
    {
        $first = array_map(static fn (int $n): array => self::item("shop-{$n}.com"), range(1, 100));
        $this->transport
            ->expect('GET', '/domains', 200, ['totalCount' => 102, 'items' => $first], ['SkipCount' => '0', 'MaxResultCount' => '100'])
            ->expect('GET', '/domains', 200, ['totalCount' => 102, 'items' => [self::item('Last.COM', 3), self::item('bad name')]], ['SkipCount' => '100', 'MaxResultCount' => '100']);

        $list = $this->lister()->listDomains();

        self::assertSame([101, 1], [count($list->domains), $list->unreadable]);
        $last = $list->domains[100];
        self::assertSame(['last.com', false, '2027-05-01T07:00:00+00:00'], [$last->name, $last->active, $last->expiresAt?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM)]);
        self::assertTrue($list->domains[0]->active);
        self::assertNull($list->domains[0]->renewsItself, 'ED-24: not told is not off');
        $this->transport->assertScriptConsumed();
    }

    public function testAnEmptyAccountIsACompleteList(): void
    {
        $this->transport->expect('GET', '/domains', 200, ['totalCount' => 0, 'items' => []]);
        self::assertSame([], $this->lister()->listDomains()->domains);
    }

    public function testAListThatMayBeShortIsRefused(): void
    {
        $full = array_map(static fn (int $n): array => self::item("shop-{$n}.com"), range(1, 100));
        $reasons = [];
        // Fewer than promised; the total changes between pages; one name twice; page two fails.
        $this->transport->expect('GET', '/domains', 200, ['totalCount' => 5, 'items' => [self::item('one.com')]])->expect('GET', '/domains', 200, ['totalCount' => 5, 'items' => []]);
        $reasons[] = $this->failure($this->lister());
        $this->transport->expect('GET', '/domains', 200, ['totalCount' => 102, 'items' => $full])->expect('GET', '/domains', 200, ['totalCount' => 101, 'items' => [self::item('last.com')]]);
        $reasons[] = $this->failure($this->lister());
        $this->transport->expect('GET', '/domains', 200, ['totalCount' => 2, 'items' => [self::item('one.com'), self::item('one.com')]]);
        $reasons[] = $this->failure($this->lister());
        $this->transport->expect('GET', '/domains', 200, ['totalCount' => 102, 'items' => $full])->expect('GET', '/domains', 500);
        $reasons[] = $this->failure($this->lister());
        self::assertSame(['list_incomplete', 'list_incomplete', 'list_incomplete', 'registrar_error'], $reasons);
    }

    /** @return iterable<string, array{int, array<string, mixed>|null, string}> */
    public static function refusals(): iterable
    {
        yield 'key refused' => [401, null, 'registrar_unauthorised'];
        yield 'sent to a sign-in page' => [302, null, 'registrar_unauthorised'];
        yield 'too fast' => [429, null, 'rate_limited'];
        yield 'down' => [503, null, 'registrar_error'];
        yield 'another shape' => [200, ['data' => []], 'registrar_error'];
        yield 'no total' => [200, ['items' => []], 'registrar_error'];
        yield 'not JSON' => [200, null, 'registrar_error'];
    }

    /** @param array<string, mixed>|null $body */
    #[DataProvider('refusals')]
    public function testARefusalIsAFixedCode(int $status, ?array $body, string $code): void
    {
        $this->transport->expect('GET', '/domains', $status, $body);
        self::assertSame($code, $this->failure($this->lister()));
    }

    public function testNoKeyAndNoAnswer(): void
    {
        self::assertSame('credential_missing', $this->failure($this->lister(false)));
        $this->transport->expectFailure('GET', '/domains');
        self::assertSame('registrar_error', $this->failure($this->lister()));
    }

    public function testTheOwnerEmailIsTheOneRegistrantsEmail(): void
    {
        $contact = static fn (string $type, mixed $email): array => ['contactType' => $type, 'eMail' => $email];
        $info = static fn (string $name, array $contacts): array => ['domainName' => $name, 'authCode' => 'secret', 'contacts' => $contacts];
        $this->transport
            ->expect('GET', '/domains/info', 200, $info('Shop.com', [$contact('Admin', 'admin@example.com'), $contact('Registrant', ' owner@example.com ')]), ['DomainName' => 'shop.com'])
            ->expect('GET', '/domains/info', 200, $info('shop.com', [$contact('Admin', 'admin@example.com')]))
            ->expect('GET', '/domains/info', 200, $info('shop.com', [$contact('Registrant', 'a@example.com'), $contact('Registrant', 'b@example.com')]))
            ->expect('GET', '/domains/info', 200, $info('shop.com', [$contact('Registrant', ['x'])]));
        $emails = [];
        for ($i = 0; $i < 4; $i++) {
            $emails[] = $this->lister()->ownerEmail('shop.com');
        }
        self::assertSame(['owner@example.com', null, null, null], $emails);
    }

    public function testAnAnswerAboutAnotherDomainIsRefused(): void
    {
        $this->transport->expect('GET', '/domains/info', 200, ['domainName' => 'other.com', 'contacts' => []]);
        $this->expectException(RegistrarListFailed::class);
        $this->lister()->ownerEmail('shop.com');
    }
}
