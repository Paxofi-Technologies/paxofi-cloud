<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Staff;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Application\Staff\StaffRoleChangeRefused;
use PaxofiCloud\Application\Staff\StaffRoleChanges;
use PaxofiCloud\Application\Staff\StaffRoles;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Role changes from the Staff page need a fresh code (identity threat model §6.31, T-65). */
final class StaffRoleChangesTest extends TestCase
{
    private const string ADMIN = 'a0000000000000000000000000000000';
    private const string ADMIN2 = 'a2000000000000000000000000000000';
    private const string AGENT = 'b0000000000000000000000000000000';
    private const string OTHER = 'c0000000000000000000000000000000';
    private const string GOOD = '123456';

    private InMemoryStaffDirectory $directory;
    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    private StaffAuthorizer $authorizer;
    private StaffRoleChanges $changes;
    /** @var list<array{string, string}> */
    private array $checked = [];

    protected function setUp(): void
    {
        $this->directory = new InMemoryStaffDirectory();
        $this->directory->add(self::ADMIN, 'active', StaffRole::SecurityAdmin);
        $this->directory->add(self::ADMIN2, 'active', StaffRole::SecurityAdmin);
        $this->directory->add(self::AGENT, 'active', StaffRole::Support);
        $this->directory->add(self::OTHER);
        $this->audit = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
        $trail = AuditFixtures::trail($this->audit);
        $this->authorizer = new StaffAuthorizer($this->directory, $trail);
        $roles = new StaffRoles($this->directory, $this->authorizer, $this->directory, new FixedClock(new \DateTimeImmutable('2026-12-10 09:00:00 UTC')), $trail);
        $this->changes = new StaffRoleChanges($roles, $this->authorizer, $this->limiter, function (string $staffId, string $code): bool {
            $this->checked[] = [$staffId, $code];

            return $code === self::GOOD;
        }, $trail);
    }

    public function testAGoodCodeGrantsAndRevokes(): void
    {
        self::assertSame(StaffRoles::ACTIVE, $this->changes->grant(self::ADMIN, self::OTHER, StaffRole::Billing, self::GOOD, AuditFixtures::client()));
        $this->authorizer->authorize(self::OTHER, Permission::RefundIssue, AuditFixtures::client());

        $this->changes->revoke(self::ADMIN, self::OTHER, StaffRole::Billing, self::GOOD, AuditFixtures::client());
        self::assertSame([], $this->directory->activeRoles(self::OTHER));
        self::assertSame([[self::ADMIN, self::GOOD], [self::ADMIN, self::GOOD]], $this->checked);
        self::assertSame([AuditEventType::STAFF_ROLE_GRANTED, AuditEventType::STAFF_ROLE_REVOKED], $this->audit->types());
    }

    public function testAWrongCodeChangesNothingAndIsAudited(): void
    {
        $this->assertRefused(StaffRoleChangeRefused::STEP_UP, fn () => $this->changes->grant(self::ADMIN, self::OTHER, StaffRole::Billing, '000000', AuditFixtures::client()));
        $this->assertRefused(StaffRoleChangeRefused::STEP_UP, fn () => $this->changes->revoke(self::ADMIN, self::AGENT, StaffRole::Support, '000000', AuditFixtures::client()));

        self::assertSame([], $this->directory->activeRoles(self::OTHER));
        self::assertSame([StaffRole::Support], $this->directory->activeRoles(self::AGENT));
        self::assertSame([AuditEventType::STAFF_ROLE_CHANGE_REFUSED, AuditEventType::STAFF_ROLE_CHANGE_REFUSED], $this->audit->types());
        self::assertSame(['actor' => self::ADMIN, 'reason' => 'step_up_failed'], $this->audit->events[0]->details);
    }

    public function testApprovingASuperAdminGrantNeedsTheApproversOwnCode(): void
    {
        self::assertSame(StaffRoles::PENDING, $this->changes->grant(self::ADMIN, self::OTHER, StaffRole::SuperAdmin, self::GOOD, AuditFixtures::client()));
        $grantId = $this->directory->pendingGrants()[0]['grant_id'] ?? '';

        $this->assertRefused(StaffRoleChangeRefused::STEP_UP, fn () => $this->changes->approve(self::ADMIN2, $grantId, 'nope', AuditFixtures::client()));
        self::assertSame([], $this->directory->activeRoles(self::OTHER));

        $this->changes->approve(self::ADMIN2, $grantId, self::GOOD, AuditFixtures::client());
        self::assertSame([StaffRole::SuperAdmin], $this->directory->activeRoles(self::OTHER));
        self::assertSame([self::ADMIN2, self::GOOD], $this->checked[2]);
    }

    public function testStaffWithoutStaffManageAreRefusedBeforeAnyCodeCheck(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        try {
            $this->changes->grant(self::AGENT, self::OTHER, StaffRole::Support, self::GOOD, AuditFixtures::client());
        } finally {
            self::assertSame([], $this->checked);
            self::assertSame([], $this->limiter->hits);
        }
    }

    public function testTheSixthTryInAWindowIsThrottledWithoutCheckingTheCode(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertRefused(StaffRoleChangeRefused::STEP_UP, fn () => $this->changes->grant(self::ADMIN, self::OTHER, StaffRole::Billing, 'bad', AuditFixtures::client()));
        }

        try {
            $this->changes->grant(self::ADMIN, self::OTHER, StaffRole::Billing, self::GOOD, AuditFixtures::client());
            self::fail('Expected the sixth try to be throttled.');
        } catch (StaffRoleChangeRefused $e) {
            self::assertSame(StaffRoleChangeRefused::THROTTLED, $e->reason);
            self::assertSame(900, $e->retryAfter);
        }
        self::assertCount(5, $this->checked);
        self::assertSame([], $this->directory->activeRoles(self::OTHER));
    }

    public function testTheRoleRulesStillApplyAfterAGoodCode(): void
    {
        $this->assertRefused(StaffRoleChangeRefused::SELF_GRANT, fn () => $this->changes->grant(self::ADMIN, self::ADMIN, StaffRole::Finance, self::GOOD, AuditFixtures::client()));
    }

    public function testTheCatalogueIsTheEnforcedRoleMatrix(): void
    {
        $catalogue = StaffRoleChanges::catalogue();

        self::assertSame(array_map(static fn (StaffRole $r): string => $r->value, StaffRole::cases()), array_column($catalogue, 'role'));
        foreach ($catalogue as $entry) {
            $role = StaffRole::from($entry['role']);
            self::assertSame($role->needsSecondApprover(), $entry['second_approver']);
            self::assertSame(array_map(static fn (Permission $p): string => $p->value, $role->permissions()), $entry['permissions']);
        }
        $finance = array_values(array_filter($catalogue, static fn (array $e): bool => $e['role'] === 'finance'))[0] ?? ['permissions' => []];
        self::assertContains('billing.refund.issue', $finance['permissions']);
        self::assertNotContains('billing.refund.approve', $finance['permissions']);
    }

    private function assertRefused(string $reason, \Closure $change): void
    {
        try {
            $change();
            self::fail('Expected the change to be refused: ' . $reason);
        } catch (StaffRoleChangeRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }
}
