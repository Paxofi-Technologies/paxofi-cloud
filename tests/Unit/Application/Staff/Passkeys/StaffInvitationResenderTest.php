<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Staff\Passkeys;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitationRefused;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitationResender;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\StaffPasskeyFixtures;
use PHPUnit\Framework\TestCase;

/** Resending a staff invitation (identity threat model §6.26, T-59). */
final class StaffInvitationResenderTest extends TestCase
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

    public function testAFreshLinkGoesToTheStoredAddressAndTheOldOneStopsWorking(): void
    {
        $first = $this->f->lastToken();

        $this->f->resender->resend(self::ADMIN, strtoupper($this->invited), AuditFixtures::client());
        $second = $this->f->lastToken();

        self::assertNotSame($first, $second);
        self::assertArrayNotHasKey(hash('sha256', $first), $this->f->store->invitations, 'the lost link no longer works');
        self::assertArrayHasKey(hash('sha256', $second), $this->f->store->invitations);
        self::assertSame(self::ADMIN, $this->f->store->invitations[hash('sha256', $second)]['invited_by']);
        self::assertNotNull($this->f->store->openInvitationForUpdate(hash('sha256', $second), $this->f->clock->now()->modify('+23 hours')), 'a full 24 hours from the resend');

        $mail = $this->f->outbox->queued[1];
        self::assertSame('Kenny@example.test', $mail['to'], 'the stored address');
        self::assertSame(EmailTemplates::STAFF_INVITATION, $mail['template']);
        self::assertSame('Kenny Temmy', $mail['parameters']['name'] ?? null);

        self::assertSame('invited', $this->f->directory->members[$this->invited]);
        self::assertSame([StaffRole::Finance], $this->f->directory->activeRoles($this->invited), 'the starting role is unchanged');

        $events = $this->f->audit->events;
        $last = end($events);
        self::assertNotFalse($last);
        self::assertSame(AuditEventType::STAFF_INVITATION_RESENT, $last->type);
        self::assertSame(['actor' => self::ADMIN, 'subject' => $this->invited], $last->details);
        self::assertStringNotContainsString($second, (string) json_encode(array_map(static fn ($e) => $e->details, $events)));
    }

    public function testOnlyAnUnfinishedInvitationCanBeResent(): void
    {
        foreach ([self::ADMIN, self::CATALOGUE, str_repeat('f', 32), 'not-an-id'] as $target) {
            $this->expectRefused(StaffInvitationRefused::NOT_INVITED, fn () => $this->f->resender->resend(self::ADMIN, $target, AuditFixtures::client()));
        }
        $this->f->directory->members[$this->invited] = 'disabled';
        $this->expectRefused(StaffInvitationRefused::NOT_INVITED, fn () => $this->f->resender->resend(self::ADMIN, $this->invited, AuditFixtures::client()));

        self::assertCount(1, $this->f->outbox->queued, 'nothing was sent');
        $events = $this->f->audit->events;
        $last = end($events);
        self::assertNotFalse($last);
        self::assertSame(AuditEventType::STAFF_INVITATION_REFUSED, $last->type);
        self::assertSame(['actor' => self::ADMIN, 'reason' => 'not_invited', 'via' => 'resend', 'subject' => $this->invited], $last->details);
    }

    public function testOnlyStaffManagersMayResend(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        try {
            $this->f->resender->resend(self::CATALOGUE, $this->invited, AuditFixtures::client());
        } finally {
            self::assertCount(1, $this->f->outbox->queued);
        }
    }

    public function testResendsAreLimitedPerMember(): void
    {
        for ($i = 0; $i < StaffInvitationResender::PER_MEMBER_PER_HOUR; $i++) {
            $this->f->resender->resend(self::ADMIN, $this->invited, AuditFixtures::client());
        }

        try {
            $this->f->resender->resend(self::ADMIN, $this->invited, AuditFixtures::client());
            self::fail('not throttled');
        } catch (StaffInvitationRefused $e) {
            self::assertSame(StaffInvitationRefused::THROTTLED, $e->reason);
            self::assertSame(3600, $e->retryAfter);
        }
        self::assertCount(1 + StaffInvitationResender::PER_MEMBER_PER_HOUR, $this->f->outbox->queued);
    }

    public function testResendsAreLimitedPerActingManager(): void
    {
        $this->f->limiter->hits['staff-invite-resend:actor:' . self::ADMIN] = StaffInvitationResender::PER_ACTOR_PER_HOUR;

        $this->expectRefused(StaffInvitationRefused::THROTTLED, fn () => $this->f->resender->resend(self::ADMIN, $this->invited, AuditFixtures::client()));
        self::assertCount(1, $this->f->outbox->queued);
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
