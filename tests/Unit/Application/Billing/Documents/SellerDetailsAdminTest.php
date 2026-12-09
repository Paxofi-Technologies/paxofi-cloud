<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Billing\Documents;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Billing\Documents\SellerDetailsAdmin;
use PaxofiCloud\Application\Billing\Documents\SellerDetailsChangeRefused;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemorySellerDetailsStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The Seller details page (THREAT-MODEL-PAYMENTS.md PD-4, PD-10, PT-68, PT-69). */
final class SellerDetailsAdminTest extends TestCase
{
    private const string CATALOGUE = 'c0000000000000000000000000000000';
    private const string FINANCE = 'f0000000000000000000000000000000';
    private const string SUPPORT = 'e0000000000000000000000000000000';
    private const string CODE = '123456';

    private InMemorySellerDetailsStore $store;
    private InMemoryAuditLog $audit;
    private SellerDetailsAdmin $admin;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $directory->add(self::FINANCE, 'active', StaffRole::Finance);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $this->store = new InMemorySellerDetailsStore();
        $this->audit = new InMemoryAuditLog();
        $trail = AuditFixtures::trail($this->audit);
        $this->admin = new SellerDetailsAdmin(
            new StaffAuthorizer($directory, $trail),
            $this->store,
            new ScriptedRateLimiter(),
            static fn (string $staffId, string $code): bool => $code === self::CODE,
            new MutableClock(new \DateTimeImmutable('2026-12-09T12:00:00Z')),
            $trail,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function input(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Paxofi Technologies Ltd',
            'address_lines' => ['12 Example Street', 'Ikeja, Lagos'],
            'rc' => '1234567',
            'tin' => '12345678-0001',
            'vat' => '',
            'email' => 'billing@example.test',
            'code' => self::CODE,
        ];
    }

    public function testNothingIsSetAtFirst(): void
    {
        $view = $this->admin->overview(self::CATALOGUE, AuditFixtures::client());

        self::assertSame(['can_manage' => true, 'complete' => false, 'details' => null, 'updated_at' => null], $view);
    }

    public function testSavingStoresTheWholeSetAndAuditsOnlyTheFieldNames(): void
    {
        $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input(['name' => '  Paxofi Technologies Ltd  ']));

        self::assertSame('Paxofi Technologies Ltd', $this->store->row['name'] ?? null);
        self::assertSame('12 Example Street|Ikeja, Lagos', $this->store->row['address'] ?? null);
        self::assertSame(self::CATALOGUE, $this->store->updatedBy);
        self::assertSame([AuditEventType::SELLER_DETAILS_CHANGED], $this->audit->types());
        $details = $this->audit->events[0]->details;
        self::assertSame('name.address.rc.tin.vat.email', $details['changed']);
        self::assertStringNotContainsString('12345678', (string) json_encode($details), 'PT-68: values are not in the audit trail');

        $view = $this->admin->overview(self::FINANCE, AuditFixtures::client());
        self::assertFalse($view['can_manage']);
        self::assertTrue($view['complete']);
        self::assertSame(['12 Example Street', 'Ikeja, Lagos'], $view['details']['address_lines'] ?? null);
        self::assertSame('2026-12-09T12:00:00+00:00', $view['updated_at']);
    }

    public function testAChangeAuditsTheFieldsThatChangedAndSavingTheSameIsANoOp(): void
    {
        $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input());
        $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input(['tin' => '87654321-0001', 'vat' => 'VAT-1']));
        $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input(['tin' => '87654321-0001', 'vat' => 'VAT-1']));

        self::assertSame([AuditEventType::SELLER_DETAILS_CHANGED, AuditEventType::SELLER_DETAILS_CHANGED], $this->audit->types());
        self::assertSame('tin.vat', $this->audit->events[1]->details['changed']);
    }

    public function testAWrongCodeIsRefusedAndAudited(): void
    {
        try {
            $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input(['code' => '000000']));
            self::fail('expected a refusal');
        } catch (SellerDetailsChangeRefused $e) {
            self::assertSame(SellerDetailsChangeRefused::STEP_UP, $e->reason);
        }
        self::assertSame([AuditEventType::SELLER_DETAILS_CHANGE_REFUSED], $this->audit->types());
        self::assertNull($this->store->row);
    }

    public function testCodeTriesAreLimited(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            try {
                $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input(['code' => '000000']));
            } catch (SellerDetailsChangeRefused) {
            }
        }
        $this->expectExceptionObject(new SellerDetailsChangeRefused(SellerDetailsChangeRefused::THROTTLED, 900));
        $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input());
    }

    public function testOnlyCatalogueManageMayChange(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        $this->admin->change(self::FINANCE, AuditFixtures::client(), self::input());
    }

    public function testCatalogueViewIsNeededToRead(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        $this->admin->overview(self::SUPPORT, AuditFixtures::client());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalid(): iterable
    {
        yield 'no name' => [['name' => ' ']];
        yield 'no TIN' => [['tin' => '']];
        yield 'no address' => [['address_lines' => []]];
        yield 'six address lines' => [['address_lines' => ['a', 'b', 'c', 'd', 'e', 'f']]];
        yield 'an empty address line' => [['address_lines' => ['a', ' ']]];
        yield 'a separator in a line' => [['address_lines' => ['a|b']]];
        yield 'a line too long' => [['address_lines' => [str_repeat('a', 77)]]];
        yield 'not a list' => [['address_lines' => ['x' => 'a']]];
        yield 'a control character' => [['name' => "Paxofi\u{202E}"]];
        yield 'a bad email' => [['email' => 'not an email']];
        yield 'a number for text' => [['rc' => 1234567]];
        yield 'an unknown field' => [['bank_account' => '0123456789']];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalid')]
    public function testInvalidValuesSaveNothing(array $overrides): void
    {
        try {
            $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input($overrides));
            self::fail('expected a refusal');
        } catch (SellerDetailsChangeRefused $e) {
            self::assertSame(SellerDetailsChangeRefused::INVALID, $e->reason);
        }
        self::assertNull($this->store->row);
        self::assertSame([], $this->audit->types());
    }

    public function testAStoredRowThatNoLongerPassesShowsAsIncomplete(): void
    {
        $this->store->row = ['name' => "Paxofi\x07", 'address' => 'Lagos', 'rc' => '', 'tin' => '1', 'vat' => '', 'email' => '', 'updated_at' => new \DateTimeImmutable('2026-12-09T10:00:00Z')];

        self::assertFalse($this->admin->overview(self::CATALOGUE, AuditFixtures::client())['complete']);
    }
}
