<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Privacy;

use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md §4.36, PV-305 and PV-306: what a customer sees once the daily sync has read the registrar. */
final class OwnedDomainTest extends TestCase
{
    private const string ACCOUNT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string DOMAIN = 'd0000000000000000000000000000001';

    private InMemoryDomainPrivacyStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryDomainPrivacyStore();
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com', 'namecheap');
        $this->store->expiry[self::DOMAIN] = new \DateTimeImmutable('2027-06-01T14:30:00Z');
    }

    /** @return array<string, mixed> */
    private function shown(): array
    {
        return ($this->store->find(self::ACCOUNT, self::DOMAIN) ?? self::fail('domain'))->toStaffArray();
    }

    public function testWithoutARecentReadOurDateIsShown(): void
    {
        $shown = $this->shown();

        self::assertSame('2027-06-01T14:30:00+00:00', $shown['expires_at']);
        self::assertNull($shown['registry_expires_at']);
        self::assertFalse($shown['gone_at_registrar']);
    }

    public function testAnEarlierRegistrarDayIsShownAtOurTimeOfDay(): void
    {
        $this->store->registryExpiry[self::DOMAIN] = new \DateTimeImmutable('2027-05-20');
        $shown = $this->shown();

        self::assertSame('2027-05-20T14:30:00+00:00', $shown['expires_at']);
        self::assertSame('2027-06-19T14:30:00+00:00', $shown['grace_ends_at'], '30 days of grace from the earlier date');
        self::assertSame('2027-05-20T00:00:00+00:00', $shown['registry_expires_at']);
        self::assertSame('2027-06-01T14:30:00+00:00', $shown['our_expires_at'], 'staff still see the date we hold');
    }

    public function testTheSameOrALaterRegistrarDayChangesNothing(): void
    {
        foreach (['2027-06-01', '2027-07-01'] as $day) {
            $this->store->registryExpiry[self::DOMAIN] = new \DateTimeImmutable($day);
            self::assertSame('2027-06-01T14:30:00+00:00', $this->shown()['expires_at'], $day);
        }
    }

    public function testADomainGoneAtTheRegistrarSaysSo(): void
    {
        $this->store->gone[self::DOMAIN] = true;

        self::assertTrue($this->shown()['gone_at_registrar']);
    }
}
