<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Identity\MfaReset;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Identity\MfaReset\MfaResetRefused;
use PaxofiCloud\Application\Identity\MfaReset\MfaResets;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\CountingPasswordHasher;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryIdentityStore;
use PaxofiCloud\Tests\Support\InMemoryMfaResetStore;
use PaxofiCloud\Tests\Support\InMemoryMfaStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Support-led two-step reset (SRS IAM-013; THREAT-MODEL-IDENTITY §6.35, T-76 to T-82). */
final class MfaResetsTest extends TestCase
{
    private const string SUPPORT = 'b2000000000000000000000000000002';
    private const string SUPPORT_2 = 'b3000000000000000000000000000003';
    private const string BILLING = 'b1000000000000000000000000000001';
    private const string GOOD_CODE = '123456';
    private const string CUSTOMER = 'id-1';

    private InMemoryIdentityStore $identities;
    private InMemoryMfaStore $mfa;
    private InMemoryMfaResetStore $store;
    private RecordingOutbox $outbox;
    private ScriptedRateLimiter $limiter;
    private MutableClock $clock;
    private InMemoryAuditLog $audit;
    private Sessions $sessions;
    private MfaResets $resets;
    /** @var list<string> */
    private array $codesChecked = [];

    protected function setUp(): void
    {
        $this->identities = new InMemoryIdentityStore();
        $this->mfa = new InMemoryMfaStore();
        $this->store = new InMemoryMfaResetStore($this->identities, $this->mfa);
        $this->outbox = new RecordingOutbox();
        $this->limiter = new ScriptedRateLimiter();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-20 09:00:00 UTC'));
        $this->audit = new InMemoryAuditLog();
        $this->sessions = new Sessions(new InMemorySessionStore(), $this->clock);
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $directory->add(self::SUPPORT_2, 'active', StaffRole::Support);
        $directory->add(self::BILLING, 'active', StaffRole::Billing);
        $trail = AuditFixtures::trail($this->audit);

        $this->resets = new MfaResets(
            $this->store,
            new ImmediateTransactions(),
            $this->limiter,
            $this->clock,
            new StaffAuthorizer($directory, $trail),
            function (string $staffId, string $code, ClientContext $client): bool {
                $this->codesChecked[] = $code;

                return $code === self::GOOD_CODE;
            },
            $this->outbox,
            $this->sessions,
            AuditFixtures::alerts($this->identities, $this->outbox),
            $trail,
        );

        $this->addCustomer(self::CUSTOMER, 'ada@example.ng', mfa: true);
    }

    private function addCustomer(string $id, string $email, bool $mfa, string $status = 'active'): void
    {
        $this->identities->identities[$id] = [
            'id' => $id,
            'email' => $email,
            'lookup' => (new EmailAddress($email))->hash(),
            'full_name' => 'Ada Okafor',
            'phone' => '+2348012345678',
            'password_hash' => (new CountingPasswordHasher())->hash('correct horse battery'),
            'status' => $status,
            'terms' => '2026-10-01',
            'verified_at' => new \DateTimeImmutable('2026-11-01 09:00:00 UTC'),
            'account_id' => 'acct-' . $id,
        ];
        if ($mfa) {
            $this->mfa->totp[$id] = ['secret_envelope' => 'sealed', 'confirmed' => true, 'last_used_step' => null];
            $this->mfa->codes['code-' . $id] = ['identity_id' => $id, 'used' => false];
        }
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array{id: string}
     */
    private function schedule(array $overrides = [], string $staffId = self::SUPPORT): array
    {
        return $this->resets->schedule($staffId, AuditFixtures::client(), [...[
            'email' => 'ada@example.ng',
            'checks' => ['sign_in_inbox', 'recent_payment'],
            'reference' => 'TKT-1042',
            'code' => self::GOOD_CODE,
        ], ...$overrides]);
    }

    /** @return array{id: string, effective_at: \DateTimeImmutable} */
    private function approved(): array
    {
        $request = $this->schedule();

        return $this->resets->approve(self::SUPPORT_2, AuditFixtures::client(), ['id' => $request['id'], 'code' => self::GOOD_CODE]);
    }

    private function refusal(callable $call): MfaResetRefused
    {
        try {
            $call();
        } catch (MfaResetRefused $e) {
            return $e;
        }
        self::fail('Expected a refusal.');
    }

    private function cancelToken(): string
    {
        foreach (array_reverse($this->outbox->queued) as $mail) {
            if ($mail['template'] === EmailTemplates::MFA_RESET_SCHEDULED) {
                return $mail['parameters']['token'];
            }
        }
        self::fail('No reset email was queued.');
    }

    public function testARequestTellsNobodyAndStartsNoClockUntilASecondMemberApproves(): void
    {
        $request = $this->schedule();

        // T-81: no email, no cancel link, no wait yet, and nothing in the customer's activity.
        self::assertSame([], $this->outbox->queued);
        $row = $this->store->resets[$request['id']];
        self::assertNull($row['token_hash']);
        self::assertNull($row['effective_at']);
        self::assertNull($row['approved_by']);
        self::assertNull($this->resets->pendingUntil(self::CUSTOMER));
        $event = array_slice($this->audit->events, -1)[0] ?? null;
        self::assertNotNull($event);
        self::assertSame(AuditEventType::MFA_RESET_REQUESTED, $event->type);
        self::assertNull($event->identityId);
        self::assertSame(['actor' => self::SUPPORT, 'reset' => $request['id'], 'checks' => 'sign_in_inbox.recent_payment', 'reference' => 'tkt-1042'], $event->details);
        // Even a day later nothing happens without approval.
        $this->clock->advance('+2 days');
        self::assertFalse($this->resets->completeAtSignIn(self::CUSTOMER, 'acct-' . self::CUSTOMER, AuditFixtures::client()));
        self::assertArrayHasKey(self::CUSTOMER, $this->mfa->totp);
    }

    public function testApprovalByAnotherMemberStartsTheTwentyFourHoursAndEmailsTheCustomer(): void
    {
        $request = $this->schedule();
        $this->clock->advance('+2 hours');

        $reset = $this->resets->approve(self::SUPPORT_2, AuditFixtures::client(), ['id' => $request['id'], 'code' => self::GOOD_CODE]);

        self::assertSame('2026-12-21T11:00:00+00:00', $reset['effective_at']->format(\DateTimeInterface::ATOM));
        $mail = $this->outbox->queued[0];
        self::assertSame('ada@example.ng', $mail['to']);
        self::assertSame(EmailTemplates::MFA_RESET_SCHEDULED, $mail['template']);
        self::assertSame('2026-12-21T11:00:00Z', $mail['parameters']['effective_at']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $mail['parameters']['token']);
        // D-1: only the hash of the cancel token is stored.
        $row = $this->store->resets[$reset['id']];
        self::assertSame(hash('sha256', $mail['parameters']['token']), $row['token_hash']);
        self::assertSame(['sign_in_inbox', 'recent_payment'], $row['checks']);
        self::assertSame('TKT-1042', $row['reference']);
        self::assertSame(self::SUPPORT, $row['staff_id']);
        self::assertSame(self::SUPPORT_2, $row['approved_by']);
        // Nothing changes yet: two-step is still on.
        self::assertTrue($this->mfa->totp[self::CUSTOMER]['confirmed']);
        $event = array_slice($this->audit->events, -1)[0] ?? null;
        self::assertNotNull($event);
        self::assertSame(AuditEventType::MFA_RESET_SCHEDULED, $event->type);
        self::assertSame(self::CUSTOMER, $event->identityId);
        self::assertSame(['actor' => self::SUPPORT_2, 'requested_by' => self::SUPPORT, 'reset' => $reset['id']], $event->details);
    }

    public function testTheMemberWhoAskedCannotApprove(): void
    {
        $request = $this->schedule();

        $e = $this->refusal(fn () => $this->resets->approve(self::SUPPORT, AuditFixtures::client(), ['id' => $request['id'], 'code' => self::GOOD_CODE]));

        self::assertSame(MfaResetRefused::SAME_PERSON, $e->reason);
        self::assertNull($this->store->resets[$request['id']]['approved_at']);
        self::assertSame([], $this->outbox->queued);
        self::assertContains(AuditEventType::MFA_RESET_REFUSED, $this->audit->types());
    }

    public function testApprovalNeedsThePermissionAndAFreshCode(): void
    {
        $request = $this->schedule();

        self::assertSame(MfaResetRefused::STEP_UP, $this->refusal(fn () => $this->resets->approve(self::SUPPORT_2, AuditFixtures::client(), ['id' => $request['id'], 'code' => '000000']))->reason);
        self::assertSame(MfaResetRefused::INVALID, $this->refusal(fn () => $this->resets->approve(self::SUPPORT_2, AuditFixtures::client(), ['id' => 'nope', 'code' => self::GOOD_CODE]))->reason);
        self::assertSame([], $this->outbox->queued);
        $this->expectException(StaffPermissionDenied::class);
        $this->resets->approve(self::BILLING, AuditFixtures::client(), ['id' => $request['id'], 'code' => self::GOOD_CODE]);
    }

    public function testAnUnapprovedRequestLapsesAfterADayAndFreesTheCustomer(): void
    {
        $request = $this->schedule();
        $this->clock->advance('+24 hours');

        self::assertSame(MfaResetRefused::NO_OPEN_RESET, $this->refusal(fn () => $this->resets->approve(self::SUPPORT_2, AuditFixtures::client(), ['id' => $request['id'], 'code' => self::GOOD_CODE]))->reason);
        $list = $this->resets->recent(self::SUPPORT, AuditFixtures::client());
        self::assertSame('lapsed', $list[0]['state']);
        // A fresh request is allowed once the old one has lapsed.
        $this->schedule();
        self::assertCount(2, $this->store->resets);
    }

    public function testApprovalIsRefusedWhenTheCustomerNoLongerHasTwoStep(): void
    {
        $request = $this->schedule();
        unset($this->mfa->totp[self::CUSTOMER]);

        self::assertSame(MfaResetRefused::NO_OPEN_RESET, $this->refusal(fn () => $this->resets->approve(self::SUPPORT_2, AuditFixtures::client(), ['id' => $request['id'], 'code' => self::GOOD_CODE]))->reason);
    }

    public function testCancellingAnUnapprovedRequestDoesNotEmailTheCustomer(): void
    {
        $request = $this->schedule();

        $this->resets->cancelByStaff(self::SUPPORT_2, AuditFixtures::client(), ['id' => $request['id'], 'code' => self::GOOD_CODE]);

        self::assertSame([], $this->outbox->queued);
        $event = array_slice($this->audit->events, -1)[0] ?? null;
        self::assertNotNull($event);
        self::assertSame(AuditEventType::MFA_RESET_CANCELLED, $event->type);
        self::assertNull($event->identityId);
        self::assertSame(MfaResetRefused::NO_OPEN_RESET, $this->refusal(fn () => $this->resets->approve(self::SUPPORT_2, AuditFixtures::client(), ['id' => $request['id'], 'code' => self::GOOD_CODE]))->reason);
    }

    public function testARecoveryHoldsDomainControlForFortyEightHours(): void
    {
        $this->approved();
        $this->clock->advance('+24 hours');
        self::assertFalse($this->store->ownerRecentlyRecovered('acct-' . self::CUSTOMER, $this->clock->now()));
        self::assertTrue($this->resets->completeAtSignIn(self::CUSTOMER, 'acct-' . self::CUSTOMER, AuditFixtures::client()));

        self::assertTrue($this->store->ownerRecentlyRecovered('acct-' . self::CUSTOMER, $this->clock->now()));
        self::assertFalse($this->store->ownerRecentlyRecovered('acct-other', $this->clock->now()));
        $this->clock->advance('+47 hours 59 minutes');
        self::assertTrue($this->store->ownerRecentlyRecovered('acct-' . self::CUSTOMER, $this->clock->now()));
        $this->clock->advance('+1 minute');
        self::assertFalse($this->store->ownerRecentlyRecovered('acct-' . self::CUSTOMER, $this->clock->now()));
    }

    public function testStaffWithoutThePermissionAreRefusedBeforeAnyCodeIsChecked(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        try {
            $this->schedule(staffId: self::BILLING);
        } finally {
            self::assertSame([], $this->codesChecked);
            self::assertSame([], $this->store->resets);
        }
    }

    public function testAWrongCodeIsRefusedAndAudited(): void
    {
        $e = $this->refusal(fn () => $this->schedule(['code' => '000000']));

        self::assertSame(MfaResetRefused::STEP_UP, $e->reason);
        self::assertSame([], $this->store->resets);
        self::assertContains(AuditEventType::MFA_RESET_REFUSED, $this->audit->types());
    }

    public function testAMalformedRequestNeverSpendsACode(): void
    {
        $e = $this->refusal(fn () => $this->schedule(['checks' => ['phone_call'], 'reference' => 'bad ref!', 'extra' => 1]));

        self::assertSame(MfaResetRefused::INVALID, $e->reason);
        self::assertArrayHasKey('checks', $e->errors);
        self::assertArrayHasKey('reference', $e->errors);
        self::assertSame('unknown_field', $e->errors['extra']);
        self::assertSame([], $this->codesChecked);
    }

    public function testUnknownChecksAndRepeatedChecksDoNotCountTowardsTwo(): void
    {
        $e = $this->refusal(fn () => $this->schedule(['checks' => ['phone_call', 'phone_call', 'asked_nicely']]));

        self::assertSame(MfaResetRefused::INVALID, $e->reason);
        self::assertArrayHasKey('checks', $e->errors);
    }

    public function testAnAddressWithoutAnActiveTwoStepCustomerGetsOneAnswer(): void
    {
        $this->addCustomer('id-2', 'no-mfa@example.ng', mfa: false);
        $this->addCustomer('id-3', 'closed@example.ng', mfa: true, status: 'closed');

        foreach (['nobody@example.ng', 'no-mfa@example.ng', 'closed@example.ng'] as $email) {
            self::assertSame(MfaResetRefused::NOT_FOUND, $this->refusal(fn () => $this->schedule(['email' => $email]))->reason, $email);
        }
        self::assertSame([], $this->outbox->queued);
    }

    public function testASecondOpenResetIsRefused(): void
    {
        // T-81: an unapproved request blocks a second one, and so does an approved reset.
        $this->schedule();
        $whileAsked = $this->refusal(fn () => $this->schedule());
        $this->store->resets = [];
        $this->approved();
        $whileWaiting = $this->refusal(fn () => $this->schedule());

        self::assertSame([MfaResetRefused::PENDING, MfaResetRefused::PENDING], [$whileAsked->reason, $whileWaiting->reason]);
        self::assertCount(1, $this->store->resets);
    }

    public function testSchedulingIsLimitedPerStaffMember(): void
    {
        $this->limiter->hits['staff:mfa_reset:' . self::SUPPORT] = MfaResets::SCHEDULES_PER_HOUR;

        $e = $this->refusal(fn () => $this->schedule());

        self::assertSame(MfaResetRefused::THROTTLED, $e->reason);
        self::assertSame(3600, $e->retryAfterSeconds);
        self::assertSame([], $this->codesChecked);
    }

    public function testTheResetIsAppliedOnlyAtTheFirstSignInAfterTheDelay(): void
    {
        $this->approved();
        $this->sessions->issue(self::CUSTOMER, 'acct-' . self::CUSTOMER, AuditFixtures::client());

        $this->clock->advance('+23 hours 59 minutes');
        self::assertFalse($this->resets->completeAtSignIn(self::CUSTOMER, 'acct-' . self::CUSTOMER, AuditFixtures::client()));
        self::assertArrayHasKey(self::CUSTOMER, $this->mfa->totp);

        $this->clock->advance('+1 minute');
        $this->sessions->issue(self::CUSTOMER, 'acct-' . self::CUSTOMER, AuditFixtures::client());
        self::assertTrue($this->resets->completeAtSignIn(self::CUSTOMER, 'acct-' . self::CUSTOMER, AuditFixtures::client()));

        self::assertArrayNotHasKey(self::CUSTOMER, $this->mfa->totp);
        self::assertSame([], $this->mfa->codes);
        self::assertSame([], $this->sessions->listFor(self::CUSTOMER), 'every session ends');
        self::assertContains(AuditEventType::MFA_RESET_COMPLETED, $this->audit->types());
        $notice = array_slice($this->outbox->queued, -1)[0] ?? null;
        self::assertNotNull($notice);
        self::assertSame(MfaResets::COMPLETED_CHANGE, $notice['parameters']['change']);
        // Done once: a later sign-in changes nothing.
        self::assertFalse($this->resets->completeAtSignIn(self::CUSTOMER, 'acct-' . self::CUSTOMER, AuditFixtures::client()));
        self::assertNull($this->resets->pendingUntil(self::CUSTOMER));
    }

    public function testTheCustomerCancelsWithTheLinkAndTheLinkWorksOnce(): void
    {
        $this->approved();
        $token = $this->cancelToken();

        $this->resets->cancelByLink(['token' => $token], AuditFixtures::client());

        self::assertNull($this->resets->pendingUntil(self::CUSTOMER));
        self::assertContains(AuditEventType::MFA_RESET_CANCELLED, $this->audit->types());
        self::assertSame(MfaResetRefused::LINK_INVALID, $this->refusal(fn () => $this->resets->cancelByLink(['token' => $token], AuditFixtures::client()))->reason);
        $this->clock->advance('+2 days');
        self::assertFalse($this->resets->completeAtSignIn(self::CUSTOMER, 'acct-' . self::CUSTOMER, AuditFixtures::client()));
        self::assertArrayHasKey(self::CUSTOMER, $this->mfa->totp);
    }

    public function testEveryUnusableLinkGetsTheSameAnswer(): void
    {
        foreach ([['token' => 'short'], ['token' => str_repeat('a', 43)], ['token' => str_repeat('a', 43), 'x' => 1], []] as $input) {
            self::assertSame(MfaResetRefused::LINK_INVALID, $this->refusal(fn () => $this->resets->cancelByLink($input, AuditFixtures::client()))->reason);
        }
    }

    public function testLinkCancelsAreLimitedPerAddress(): void
    {
        $this->limiter->hits['mfa_reset_cancel:ip:' . hash('sha256', '198.51.100.7')] = MfaResets::CANCEL_LINKS_PER_IP;

        self::assertSame(MfaResetRefused::THROTTLED, $this->refusal(fn () => $this->resets->cancelByLink(['token' => str_repeat('a', 43)], AuditFixtures::client()))->reason);
    }

    public function testTheSignedInCustomerCancelsFromSecurity(): void
    {
        $this->approved();
        self::assertNotNull($this->resets->pendingUntil(self::CUSTOMER));

        $this->resets->cancelByCustomer(self::CUSTOMER, AuditFixtures::client());

        self::assertNull($this->resets->pendingUntil(self::CUSTOMER));
        self::assertSame(MfaResetRefused::NO_OPEN_RESET, $this->refusal(fn () => $this->resets->cancelByCustomer(self::CUSTOMER, AuditFixtures::client()))->reason);
    }

    public function testStaffCancelWithAFreshCode(): void
    {
        $reset = $this->approved();

        self::assertSame(MfaResetRefused::STEP_UP, $this->refusal(fn () => $this->resets->cancelByStaff(self::SUPPORT, AuditFixtures::client(), ['id' => $reset['id'], 'code' => '000000']))->reason);
        $this->resets->cancelByStaff(self::SUPPORT, AuditFixtures::client(), ['id' => $reset['id'], 'code' => self::GOOD_CODE]);

        self::assertSame('staff:' . self::SUPPORT, $this->store->resets[$reset['id']]['cancelled_by']);
        self::assertSame(MfaResetRefused::NO_OPEN_RESET, $this->refusal(fn () => $this->resets->cancelByStaff(self::SUPPORT, AuditFixtures::client(), ['id' => $reset['id'], 'code' => self::GOOD_CODE]))->reason);
    }

    public function testTheStaffListMasksTheAddressAndShowsState(): void
    {
        $request = $this->schedule();

        $list = $this->resets->recent(self::SUPPORT, AuditFixtures::client());
        self::assertCount(1, $list);
        self::assertStringNotContainsString('ada@example.ng', $list[0]['email']);
        self::assertSame('awaiting_approval', $list[0]['state']);
        self::assertNull($list[0]['effective_at']);
        self::assertTrue($list[0]['mine']);
        self::assertFalse($this->resets->recent(self::SUPPORT_2, AuditFixtures::client())[0]['mine']);
        self::assertSame('TKT-1042', $list[0]['reference']);

        $this->resets->approve(self::SUPPORT_2, AuditFixtures::client(), ['id' => $request['id'], 'code' => self::GOOD_CODE]);
        $list = $this->resets->recent(self::SUPPORT, AuditFixtures::client());
        self::assertSame('pending', $list[0]['state']);
        self::assertSame(self::SUPPORT_2, $list[0]['approved_by']);
        $this->expectException(StaffPermissionDenied::class);
        $this->resets->recent(self::BILLING, AuditFixtures::client());
    }
}
