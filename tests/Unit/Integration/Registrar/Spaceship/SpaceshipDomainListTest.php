<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Domains\Existing\RegistrarDomain;
use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipDomainList;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/** The domains in our Spaceship account, in the shape of its published API (THREAT-MODEL-EXISTING-DOMAINS.md ED-1, ED-4, ED-6; E-06). */
final class SpaceshipDomainListTest extends TestCase
{
    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function lister(bool $credential = true): SpaceshipDomainList
    {
        $stored = json_encode(['api_key' => str_repeat('k', 20), 'api_secret' => str_repeat('s', 40)], JSON_THROW_ON_ERROR); // gitleaks:allow (fake test key)

        return new SpaceshipDomainList(new SpaceshipClient($this->transport, new StaticCredentialSource($credential ? ['spaceship-production' => $stored] : []), 'spaceship-production', new RegistrarWriteGuard(false, AuditFixtures::trail())));
    }

    /** @return array<string, mixed> */
    private static function item(string $name, string $status = 'registered'): array
    {
        return ['name' => $name, 'lifecycleStatus' => $status, 'registrationDate' => '2025-05-01T10:00:00.000Z', 'expirationDate' => '2027-05-01T10:00:00.000Z'];
    }

    /** @param \Closure(): mixed $read */
    private static function failure(\Closure $read): string
    {
        try {
            $read();
        } catch (RegistrarListFailed $e) {
            return $e->reason;
        }
        self::fail('the answer was accepted');
    }

    public function testTheRegistrarsOwnRenewalIsRead(): void
    {
        // ED-24.
        $this->transport->expect('GET', '/domains', 200, ['total' => 3, 'items' => [['autoRenew' => true] + self::item('a.com'), ['autoRenew' => false] + self::item('b.com'), ['autoRenew' => 'no'] + self::item('c.com')]]);

        self::assertSame([true, false, null], array_map(static fn (RegistrarDomain $d): ?bool => $d->renewsItself, $this->lister()->listDomains()->domains));
    }

    public function testEveryPageIsRead(): void
    {
        $first = array_map(static fn (int $n): array => self::item("shop-{$n}.com"), range(1, 100));
        $this->transport
            ->expect('GET', '/domains', 200, ['total' => 102, 'items' => $first], ['take' => '100', 'skip' => '0', 'orderBy' => 'name'])
            ->expect('GET', '/domains', 200, ['total' => 102, 'items' => [self::item('Last.COM', 'grace1'), self::item('bad name')]], ['take' => '100', 'skip' => '100', 'orderBy' => 'name']);
        $list = $this->lister()->listDomains();
        self::assertSame([101, 1], [count($list->domains), $list->unreadable]);
        self::assertSame(['shop-1.com', true, '2027-05-01', '2025-05-01'], [$list->domains[0]->name, $list->domains[0]->active, $list->domains[0]->expiresAt?->format('Y-m-d'), $list->domains[0]->registeredAt?->format('Y-m-d')]);
        self::assertSame(['last.com', false], [$list->domains[100]->name, $list->domains[100]->active]);
    }

    public function testAListThatDoesNotAddUpIsRefused(): void
    {
        $this->transport->expect('GET', '/domains', 200, ['total' => 3, 'items' => [self::item('a.com')]])->expect('GET', '/domains', 200, ['total' => 3, 'items' => []]);
        $reasons = [self::failure($this->lister()->listDomains(...))];
        $this->transport->expect('GET', '/domains', 200, ['total' => 2, 'items' => [self::item('a.com')]])->expect('GET', '/domains', 200, ['total' => 1, 'items' => []]);
        $reasons[] = self::failure($this->lister()->listDomains(...));
        $this->transport->expect('GET', '/domains', 200, ['items' => []]);
        $reasons[] = self::failure($this->lister()->listDomains(...));
        $reasons[] = self::failure($this->lister(false)->listDomains(...));
        self::assertSame(['list_incomplete', 'list_incomplete', 'registrar_error', 'credential_missing'], $reasons);
    }

    public function testTheOwnerIsReadFromTheRegistrantContact(): void
    {
        $this->transport
            ->expect('GET', '/domains/a.com', 200, ['name' => 'a.com', 'contacts' => ['registrant' => '1ZdMXpapqp9sle5dl8BlppTJXAzf5']])
            ->expect('GET', '/contacts/1ZdMXpapqp9sle5dl8BlppTJXAzf5', 200, ['firstName' => 'Ada', 'email' => 'ada@example.ng']);
        self::assertSame('ada@example.ng', $this->lister()->ownerEmail('a.com'));
        $this->transport->expect('GET', '/domains/a.com', 200, ['name' => 'a.com', 'contacts' => ['registrant' => '../domains']]);
        self::assertNull($this->lister()->ownerEmail('a.com'), 'an odd contact id never goes in a path');
        $this->transport->expect('GET', '/domains/a.com', 200, ['name' => 'other.com', 'contacts' => []]);
        self::assertSame('registrar_error', self::failure(fn () => $this->lister()->ownerEmail('a.com')));
        $this->transport->expect('GET', '/domains/a.com', 403, []);
        self::assertSame('registrar_unauthorised', self::failure(fn () => $this->lister()->ownerEmail('a.com')));
    }
}
