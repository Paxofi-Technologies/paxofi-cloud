<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Staff\Passkeys;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitationCanceller;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitationRefused;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\StaffPasskeyFixtures;
use PHPUnit\Framework\TestCase;

/** Cancelling a staff invitation (identity threat model §6.27, T-60). */
final class StaffInvitationCancellerTest extends TestCase
{
    private const string ADMIN = 'a0000000000000000000000000000000';
    private const string CATALOGUE = 'c0000000000000000000000000000000';

    private StaffPasskeyFixtures $f;
    private string $invited;

    protected function setUp(): void
    {
        $this->f = new StaffPasskeyFixtures();
        $this->f->directory->add(self::ADMIN, 'active', StaffRole::SecurityAdmin);
        $this->f->directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $this->invited = $this->f->invitations->invite(self::ADMIN, 'Kenny@Example.test', 'Kenny Temmy', StaffRole::Finance, AuditFixtures::client());
    }

    public function testTheLinkStopsWorkingTheGrantsAreRevokedAndTheMemberIsKeptAsDisabled(): void
    {
        $link = $this->f->lastToken();
        $this->f->directory->addGrant(str_repeat('9', 32), $this->invited, StaffRole::SuperAdmin, 'pending', self::ADMIN, $this->f->clock->now());

        $this->f->canceller->cancel(self::ADMIN, strtoupper($this->invited), AuditFixtures::client());

        self::assertArrayNotHasKey(hash('sha256', $link), $this->f->store->invitations, 'the link in the inbox no longer works');
        self::assertSame('disabled', $this->f->directory->members[$this->invited], 'kept, not deleted');
        self::assertSame([], $this->f->directory->activeRoles($this->invited));
        self::assertFalse($this->f->directory->hasOpenGrant($this->invited, StaffRole::Finance));
        self::assertFalse($this->f->directory->hasOpenGrant($this->invited, StaffRole::SuperAdmin), 'a pending grant is revoked too');
        self::assertCount(1, $this->f->outbox->queued, 'nothing is emailed');

        $events = $this->f->audit->events;
        $last = end($events);
        self::assertNotFalse($last);
        self::assertSame(AuditEventType::STAFF_INVITATION_CANCELLED, $last->type);
        self::assertSame(['actor' => self::ADMIN, 'subject' => $this->invited], $last->details);
    }

    public function testACancelledInvitationCannotBeResentOrCancelledAgainAndTheAddressStaysTaken(): void
    {
        $this->f->canceller->cancel(self::ADMIN, $this->invited, AuditFixtures::client());

        $this->expectRefused(StaffInvitationRefused::NOT_INVITED, fn () => $this->f->resender->resend(self::ADMIN, $this->invited, AuditFixtures::client()));
        $this->expectRefused(StaffInvitationRefused::NOT_INVITED, fn () => $this->f->canceller->cancel(self::ADMIN, $this->invited, AuditFixtures::client()));
        $this->expectRefused(StaffInvitationRefused::ALREADY_STAFF, fn () => $this->f->invitations->invite(self::ADMIN, 'kenny@example.test', 'Kenny Temmy', StaffRole::Finance, AuditFixtures::client()));
        self::assertCount(1, $this->f->outbox->queued);
    }

    public function testOnlyAnUnfinishedInvitationCanBeCancelled(): void
    {
        foreach ([self::ADMIN, self::CATALOGUE, str_repeat('f', 32), 'not-an-id'] as $target) {
            $this->expectRefused(StaffInvitationRefused::NOT_INVITED, fn () => $this->f->canceller->cancel(self::ADMIN, $target, AuditFixtures::client()));
        }

        self::assertSame('active', $this->f->directory->members[self::CATALOGUE], 'an active member is never touched');
        self::assertSame([StaffRole::Catalogue], $this->f->directory->activeRoles(self::CATALOGUE));
        $events = $this->f->audit->events;
        $last = end($events);
        self::assertNotFalse($last);
        self::assertSame(AuditEventType::STAFF_INVITATION_REFUSED, $last->type);
        self::assertSame(['actor' => self::ADMIN, 'reason' => 'not_invited', 'via' => 'cancel'], $last->details, 'a malformed ID is not echoed into the audit log');
    }

    public function testOnlyStaffManagersMayCancel(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        try {
            $this->f->canceller->cancel(self::CATALOGUE, $this->invited, AuditFixtures::client());
        } finally {
            self::assertSame('invited', $this->f->directory->members[$this->invited]);
        }
    }

    public function testCancellationsAreLimitedPerActingManager(): void
    {
        $this->f->limiter->hits['staff-invite-cancel:actor:' . self::ADMIN] = StaffInvitationCanceller::PER_ACTOR_PER_HOUR;

        try {
            $this->f->canceller->cancel(self::ADMIN, $this->invited, AuditFixtures::client());
            self::fail('not throttled');
        } catch (StaffInvitationRefused $e) {
            self::assertSame(StaffInvitationRefused::THROTTLED, $e->reason);
            self::assertSame(3600, $e->retryAfter);
        }
        self::assertSame('invited', $this->f->directory->members[$this->invited]);
    }

    private function expectRefused(string $reason, \Closure $call): void
    {
        try {
            $call();
            self::fail('accepted');
        } catch (StaffInvitationRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }
}
