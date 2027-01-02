<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Staff;

use PaxofiCloud\Application\Contracts\AttentionCountSource;
use PaxofiCloud\Application\Staff\AttentionArea;
use PaxofiCloud\Application\Staff\AttentionCounts;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The counts beside menu pages in the staff console (identity §6.39, T-86). */
final class AttentionCountsTest extends TestCase
{
    private const string NOW = '2026-12-31T10:00:00Z';

    private RecordingAttentionSource $source;
    private InMemoryStaffDirectory $directory;

    protected function setUp(): void
    {
        $this->source = new RecordingAttentionSource();
        $this->directory = new InMemoryStaffDirectory();
    }

    private function counts(): AttentionCounts
    {
        return new AttentionCounts($this->directory, $this->source, new MutableClock(new \DateTimeImmutable(self::NOW)));
    }

    /** @return iterable<string, array{list<StaffRole>, list<string>}> */
    public static function roles(): iterable
    {
        yield 'support: tickets and two-step resets' => [[StaffRole::Support], ['support', 'mfa-resets']];
        // Billing asks to record outside refunds (payments ER-11), so those orders wait for them.
        yield 'billing: tickets, orders, refunds to decide and reconciliation' => [[StaffRole::Billing], ['support', 'orders', 'refunds', 'reconciliation']];
        yield 'provisioning operator: tickets, orders, domain proposals and reconciliation' => [[StaffRole::ProvisioningOperator], ['support', 'orders', 'existing-domains', 'reconciliation']];
        yield 'abuse: tickets and reports' => [[StaffRole::Abuse], ['support', 'abuse-reports']];
        yield 'catalogue: reconciliation' => [[StaffRole::Catalogue], ['reconciliation']];
        // Finance requests refunds but never approves them (§6.31), so nothing on Refunds waits for them;
        // it may ask to record an outside refund, so those orders do.
        yield 'finance: orders and reconciliation' => [[StaffRole::Finance], ['orders', 'reconciliation']];
        yield 'security admin: switch requests and staff grants' => [[StaffRole::SecurityAdmin], ['switches', 'staff']];
        yield 'super admin: every page' => [[StaffRole::SuperAdmin], ['support', 'abuse-reports', 'orders', 'refunds', 'existing-domains', 'mfa-resets', 'reconciliation', 'switches', 'staff']];
        yield 'two roles add up' => [[StaffRole::Support, StaffRole::SecurityAdmin], ['support', 'mfa-resets', 'switches', 'staff']];
    }

    /**
     * @param list<StaffRole> $roles
     * @param list<string> $pages
     */
    #[DataProvider('roles')]
    public function testEachRoleSeesOnlyThePagesItMayOpenAndActOn(array $roles, array $pages): void
    {
        $this->directory->add('a1000000000000000000000000000001', 'active', ...$roles);

        $answer = $this->counts()->forStaff('a1000000000000000000000000000001');

        self::assertSame($pages, array_keys($answer['counts']));
        // Only what may be shown is counted at all.
        $methods = [];
        foreach ($pages as $page) {
            $methods[] = RecordingAttentionSource::METHODS[$page];
        }
        self::assertSame($methods, $this->source->asked);
        self::assertSame('2026-12-31T10:00:00+00:00', $answer['counted_at']);
    }

    public function testCountsComeFromTheSourceForThisMember(): void
    {
        $this->directory->add('a1000000000000000000000000000001', 'active', StaffRole::SuperAdmin);

        $answer = $this->counts()->forStaff('a1000000000000000000000000000001');

        self::assertSame([
            'support' => 1,
            'abuse-reports' => 9,
            'orders' => 2,
            'refunds' => 3,
            'existing-domains' => 4,
            'mfa-resets' => 5,
            'reconciliation' => 6,
            'switches' => 7,
            'staff' => 8,
        ], $answer['counts']);
        // A different person decides: the source is told who is asking.
        self::assertSame(['a1000000000000000000000000000001'], array_values(array_unique($this->source->staff)));
        // T-81: a reset request lapses 24 hours after it was made, as the approval checks.
        self::assertEquals(new \DateTimeImmutable('2026-12-30T10:00:00Z'), $this->source->mfaCutoff);
        self::assertEquals(new \DateTimeImmutable(self::NOW), $this->source->switchesNow);
    }

    /** @return iterable<string, array{string}> */
    public static function inactive(): iterable
    {
        yield 'disabled' => ['disabled'];
        yield 'invited' => ['invited'];
    }

    #[DataProvider('inactive')]
    public function testAMemberWhoIsNotActiveGetsNoCountsAndNothingIsRead(string $status): void
    {
        $this->directory->add('a1000000000000000000000000000001', $status, StaffRole::SuperAdmin);

        self::assertSame([], $this->counts()->forStaff('a1000000000000000000000000000001')['counts']);
        self::assertSame([], $this->source->asked);
    }

    public function testAnUnknownMemberGetsNoCounts(): void
    {
        self::assertSame([], $this->counts()->forStaff('a1000000000000000000000000000009')['counts']);
        self::assertSame([], $this->source->asked);
    }

    /** @return iterable<string, array{list<StaffRole>, bool, bool}> */
    public static function orderWork(): iterable
    {
        yield 'provisioning operator: holds and jobs only' => [[StaffRole::ProvisioningOperator], true, false];
        yield 'billing: outside refunds only' => [[StaffRole::Billing], false, true];
        yield 'finance: outside refunds only' => [[StaffRole::Finance], false, true];
        yield 'super admin: both' => [[StaffRole::SuperAdmin], true, true];
        yield 'two roles add up' => [[StaffRole::ProvisioningOperator, StaffRole::Billing], true, true];
    }

    /** @param list<StaffRole> $roles */
    #[DataProvider('orderWork')]
    public function testOrdersCountsOnlyTheOrderWorkThisMemberMayActOn(array $roles, bool $holdsAndJobs, bool $outsideRefunds): void
    {
        $this->directory->add('a1000000000000000000000000000001', 'active', ...$roles);

        $this->counts()->forStaff('a1000000000000000000000000000001');

        self::assertSame([$holdsAndJobs, $outsideRefunds], $this->source->orderWork);
    }

    public function testOrdersNeedsOneOfTheActionsOnItsWorkAsWellAsThePage(): void
    {
        self::assertSame([Permission::ProvisioningJobManage, Permission::RefundIssue], AttentionArea::Orders->actsWithAnyOf());
        // Support opens Orders (customer.view) but acts on neither holds, jobs nor outside refunds.
        $this->directory->add('a1000000000000000000000000000001', 'active', StaffRole::Support);

        self::assertArrayNotHasKey('orders', $this->counts()->forStaff('a1000000000000000000000000000001')['counts']);
        self::assertNotContains('ordersNeedingStaff', $this->source->asked);
        foreach (AttentionArea::cases() as $area) {
            if ($area !== AttentionArea::Orders) {
                self::assertSame([], $area->actsWithAnyOf(), $area->value);
            }
        }
    }

    public function testEveryPageNeedsThePermissionThatOpensIt(): void
    {
        // The console's own table (ADMIN_PAGES in AdminApp.tsx) opens each page with the first permission listed.
        $opens = [
            'support' => Permission::TicketReply,
            'abuse-reports' => Permission::ServiceSuspendAbuse,
            'orders' => Permission::CustomerView,
            'refunds' => Permission::RefundIssue,
            'existing-domains' => Permission::CustomerView,
            'mfa-resets' => Permission::CustomerMfaReset,
            'reconciliation' => Permission::ReportsView,
            'switches' => Permission::OperationsSwitchesView,
            'staff' => Permission::StaffManage,
        ];
        foreach (AttentionArea::cases() as $area) {
            self::assertSame($opens[$area->value], $area->needs()[0], $area->value);
        }
        self::assertCount(count($opens), AttentionArea::cases());
    }
}

/** Answers a different number for each page and remembers what it was asked. */
final class RecordingAttentionSource implements AttentionCountSource
{
    public const array METHODS = [
        'support' => 'supportWaiting',
        'abuse-reports' => 'abuseReportsWaiting',
        'orders' => 'ordersNeedingStaff',
        'refunds' => 'refundsToDecide',
        'existing-domains' => 'domainProposalsToDecide',
        'mfa-resets' => 'mfaResetsToApprove',
        'reconciliation' => 'reconciliationOpen',
        'switches' => 'switchRequestsToApprove',
        'staff' => 'staffGrantsToApprove',
    ];

    /** @var list<string> */
    public array $asked = [];
    /** @var list<string> */
    public array $staff = [];
    public ?\DateTimeImmutable $mfaCutoff = null;
    public ?\DateTimeImmutable $switchesNow = null;
    /** @var list<bool> */
    public array $orderWork = [];

    public function supportWaiting(): int
    {
        $this->asked[] = __FUNCTION__;

        return 1;
    }

    public function abuseReportsWaiting(): int
    {
        $this->asked[] = __FUNCTION__;

        return 9;
    }

    public function ordersNeedingStaff(bool $holdsAndJobs, bool $outsideRefunds): int
    {
        $this->asked[] = __FUNCTION__;
        $this->orderWork = [$holdsAndJobs, $outsideRefunds];

        return 2;
    }

    public function refundsToDecide(string $staffId): int
    {
        $this->asked[] = __FUNCTION__;
        $this->staff[] = $staffId;

        return 3;
    }

    public function domainProposalsToDecide(string $staffId): int
    {
        $this->asked[] = __FUNCTION__;
        $this->staff[] = $staffId;

        return 4;
    }

    public function mfaResetsToApprove(string $staffId, \DateTimeImmutable $requestedAfter): int
    {
        $this->asked[] = __FUNCTION__;
        $this->staff[] = $staffId;
        $this->mfaCutoff = $requestedAfter;

        return 5;
    }

    public function reconciliationOpen(): int
    {
        $this->asked[] = __FUNCTION__;

        return 6;
    }

    public function switchRequestsToApprove(string $staffId, \DateTimeImmutable $now): int
    {
        $this->asked[] = __FUNCTION__;
        $this->staff[] = $staffId;
        $this->switchesNow = $now;

        return 7;
    }

    public function staffGrantsToApprove(string $staffId): int
    {
        $this->asked[] = __FUNCTION__;
        $this->staff[] = $staffId;

        return 8;
    }
}
