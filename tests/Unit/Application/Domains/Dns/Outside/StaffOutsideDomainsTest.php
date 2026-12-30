<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Dns\Outside;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainRefused;
use PaxofiCloud\Application\Domains\Dns\Outside\StaffOutsideDomains;
use PaxofiCloud\Application\Domains\Dns\StaffDomainDns;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDnsZoneStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryOutsideDomainStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\InMemoryStaffDnsStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-411 (PV-T178): staff switch an outside domain's DNS off for abuse, and another member on. */
final class StaffOutsideDomainsTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string ANN = 'b1000000000000000000000000000001';
    private const string BEN = 'b2000000000000000000000000000002';
    private const string CATALOGUE = 'b3000000000000000000000000000003';

    private InMemoryOutsideDomainStore $store;
    private InMemoryAuditLog $audit;
    private StaffOutsideDomains $staff;
    private StaffDomainDns $page;
    private int $codes = 0;

    protected function setUp(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2027-02-01T09:00:00Z'));
        $this->store = new InMemoryOutsideDomainStore();
        $this->store->put(self::DOMAIN, self::ACCOUNT, 'shop.com', ['verifiedAt' => $clock->now(), 'usesOurs' => true]);
        $this->audit = new InMemoryAuditLog();
        $trail = AuditFixtures::trail($this->audit);
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::ANN, 'active', StaffRole::SuperAdmin);
        $directory->add(self::BEN, 'active', StaffRole::SuperAdmin);
        $directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $authorizer = new StaffAuthorizer($directory, $trail);
        $verify = function (string $staffId, string $code, ClientContext $client): bool {
            $this->codes++;

            return $code === '123456';
        };
        $this->staff = new StaffOutsideDomains($this->store, $authorizer, new ScriptedRateLimiter(), $verify, $clock, $trail);
        $domains = new InMemoryDomainPrivacyStore();
        $zones = new InMemoryDnsZoneStore($domains, $this->store);
        $this->page = new StaffDomainDns(new InMemoryStaffDnsStore($zones), $zones, $domains, $authorizer, new ScriptedRateLimiter(), $verify, $clock, $trail, $this->store);
    }

    /** @param array<string, mixed> $input */
    private function change(string $staff, array $input = []): void
    {
        $this->staff->change($staff, AuditFixtures::client(), $input + ['domain_id' => self::DOMAIN, 'suspend' => true, 'reason' => 'Phishing page reported', 'code' => '123456']);
    }

    /** @param array<string, mixed> $input */
    private function refusal(string $staff, array $input): string
    {
        try {
            $this->change($staff, $input);
        } catch (OutsideDomainRefused $e) {
            return $e->reason;
        }
        self::fail('accepted');
    }

    public function testASecondMemberSwitchesItOnAgain(): void
    {
        $this->change(self::ANN);
        self::assertNotNull($this->store->domains[self::DOMAIN]->suspendedAt);
        self::assertSame(OutsideDomainRefused::NOT_CHANGED, $this->refusal(self::BEN, []), 'suspended already');
        self::assertSame(OutsideDomainRefused::NOT_CHANGED, $this->refusal(self::ANN, ['suspend' => false]), 'never the same member');
        $this->change(self::BEN, ['suspend' => false]);
        self::assertNull($this->store->domains[self::DOMAIN]->suspendedAt);

        self::assertSame([AuditEventType::OUTSIDE_DOMAIN_SUSPENDED, AuditEventType::OUTSIDE_DOMAIN_REFUSED, AuditEventType::OUTSIDE_DOMAIN_REFUSED, AuditEventType::OUTSIDE_DOMAIN_RESTORED], $this->audit->types());
        self::assertSame(self::ACCOUNT, $this->audit->events[0]->accountId);
        self::assertStringNotContainsString('Phishing', (string) json_encode(array_column($this->audit->events, 'details')), 'the written reason stays on the row');
    }

    public function testWhatIsRefused(): void
    {
        foreach ([['domain_id' => 'x'], ['suspend' => 'yes'], ['reason' => ' '], ['reason' => "a\nb"], ['reason' => str_repeat('a', 501)], ['extra' => 1]] as $input) {
            // Each member may try a code five times in a quarter of an hour.
            $this->setUp();
            self::assertSame(OutsideDomainRefused::MALFORMED, $this->refusal(self::ANN, $input));
            self::assertSame(0, $this->codes, 'a malformed request never spends a code');
        }
        self::assertSame(OutsideDomainRefused::STEP_UP, $this->refusal(self::ANN, ['code' => '000000']));
        self::assertSame(OutsideDomainRefused::NOT_FOUND, $this->refusal(self::ANN, ['domain_id' => str_repeat('0', 32)]));
        self::assertNull($this->store->domains[self::DOMAIN]->suspendedAt);
        for ($i = 0; $i < 2; $i++) {
            $this->refusal(self::ANN, ['code' => '000000']);
        }
        self::assertSame(OutsideDomainRefused::TOO_MANY, $this->refusal(self::ANN, []));

        $this->expectException(StaffPermissionDenied::class);
        $this->change(self::CATALOGUE);
    }

    public function testStaffFindItByNameOnlyOnceItIsProven(): void
    {
        $page = $this->page->view(self::ANN, 'shop.com', AuditFixtures::client());
        self::assertIsArray($page['domain']);
        self::assertSame([self::DOMAIN, true, null, 'all', false, null], [
            $page['domain']['id'], $page['domain']['outside'], $page['domain']['expires_at'], $page['domain']['uses_our_nameservers'], $page['domain']['abuse_hold'], $page['domain']['unavailable_reason'],
        ]);

        $this->change(self::ANN);
        $page = $this->page->view(self::ANN, 'shop.com', AuditFixtures::client());
        self::assertIsArray($page['domain']);
        self::assertTrue($page['domain']['abuse_hold']);

        $this->store->put(self::DOMAIN, self::ACCOUNT, 'shop.com');
        $this->expectException(\PaxofiCloud\Application\Domains\Dns\StaffDnsRefused::class);
        $this->page->view(self::ANN, 'shop.com', AuditFixtures::client());
    }
}
