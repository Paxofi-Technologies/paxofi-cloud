<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Provisioning;

use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\StaffJobAction;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-26 to PV-30, PV-T17, PV-T19. */
final class StaffJobActionTest extends TestCase
{
    public function testRetryIsAlwaysAllowedAndKeepsTheJobGoing(): void
    {
        self::assertNull(StaffJobAction::Retry->refusal('writes_disabled', false, false));
        self::assertNull(StaffJobAction::Retry->refusal('worker_lost', true, false), 'a retry keeps the uncertain flag, so it needs no confirmation');
        self::assertSame(JobState::Queued, StaffJobAction::Retry->nextState());
    }

    public function testThePriceIsApprovedOnlyOnACertainHeldJob(): void
    {
        self::assertNull(StaffJobAction::ApprovePrice->refusal('loss_hold', false, false));
        self::assertNull(StaffJobAction::ApprovePrice->refusal('cost_unknown', false, false));
        self::assertSame(StaffJobAction::NOT_ALLOWED, StaffJobAction::ApprovePrice->refusal('writes_disabled', false, false));
        self::assertSame(StaffJobAction::NOT_ALLOWED, StaffJobAction::ApprovePrice->refusal('loss_hold', true, true));
        self::assertSame(StaffJobAction::NOT_ALLOWED, StaffJobAction::ApprovePrice->refusal(null, false, false));
    }

    public function testRegisterAgainNeedsAnUncertainJobAndTheConfirmation(): void
    {
        self::assertSame(StaffJobAction::NOT_ALLOWED, StaffJobAction::RegisterAgain->refusal('writes_disabled', false, true));
        self::assertSame(StaffJobAction::CONFIRM_REQUIRED, StaffJobAction::RegisterAgain->refusal('registration_unconfirmed', true, false));
        self::assertNull(StaffJobAction::RegisterAgain->refusal('registration_unconfirmed', true, true));
    }

    public function testGivingUpAnUncertainJobNeedsTheConfirmation(): void
    {
        self::assertNull(StaffJobAction::GiveUp->refusal('registrar_unsupported', false, false));
        self::assertSame(StaffJobAction::CONFIRM_REQUIRED, StaffJobAction::GiveUp->refusal('worker_lost', true, false));
        self::assertNull(StaffJobAction::GiveUp->refusal('worker_lost', true, true));
        self::assertSame(JobState::Failed, StaffJobAction::GiveUp->nextState());
    }

    public function testTheOfferedActionsMatchTheRules(): void
    {
        self::assertSame([StaffJobAction::Retry, StaffJobAction::ApprovePrice, StaffJobAction::GiveUp], StaffJobAction::offeredFor('loss_hold', false));
        self::assertSame([StaffJobAction::Retry, StaffJobAction::RegisterAgain, StaffJobAction::GiveUp], StaffJobAction::offeredFor('worker_lost', true));
        self::assertSame([StaffJobAction::Retry, StaffJobAction::GiveUp], StaffJobAction::offeredFor('writes_disabled', false));
    }

    public function testOnlyAStaffActionLeavesNeedsStaff(): void
    {
        self::assertSame([JobState::Queued, JobState::Failed], JobState::NeedsStaff->next());
    }
}
