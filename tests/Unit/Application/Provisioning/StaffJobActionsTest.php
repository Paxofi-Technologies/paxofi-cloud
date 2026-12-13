<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Provisioning\StaffJobActionRefused;
use PaxofiCloud\Application\Provisioning\StaffJobActions;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\StaffJobAction;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryProvisioningJobStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Staff actions on jobs that need staff (THREAT-MODEL-PROVISIONING.md §4.2, PV-25 to PV-31; PV-T16 to PV-T20). */
final class StaffJobActionsTest extends TestCase
{
    private const string OPERATOR = 'b1000000000000000000000000000001';
    private const string BILLING = 'b2000000000000000000000000000002';
    private const string ORDER = 'c1000000000000000000000000000001';
    private const string JOB = 'e1000000000000000000000000000001';
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string GOOD_CODE = '123456';

    private InMemoryProvisioningJobStore $jobs;
    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    /** @var list<string> */
    private array $codesChecked = [];

    protected function setUp(): void
    {
        $this->jobs = new InMemoryProvisioningJobStore();
        $this->jobs->paid(self::ORDER);
        $this->jobs->orders[self::ORDER] = ['status' => OrderStatus::Fulfilling, 'account' => self::ACCOUNT] + $this->jobs->orders[self::ORDER];
        $this->waiting('writes_disabled', false);
        $this->audit = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
    }

    private function waiting(string $code, bool $uncertain, int $attempts = 6): void
    {
        $this->jobs->jobs[self::JOB] = [
            'order_id' => self::ORDER, 'line_no' => 1, 'kind' => JobKind::DomainRegister, 'state' => JobState::NeedsStaff,
            'attempts' => $attempts, 'uncertain' => $uncertain, 'next' => null, 'token' => null, 'until' => null, 'code' => $code, 'ref' => null,
        ];
    }

    private function service(): StaffJobActions
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::OPERATOR, 'active', StaffRole::ProvisioningOperator);
        $directory->add(self::BILLING, 'active', StaffRole::Billing);
        $trail = AuditFixtures::trail($this->audit);

        return new StaffJobActions(
            new StaffAuthorizer($directory, $trail),
            $this->jobs,
            $this->limiter,
            function (string $staffId, string $code, ClientContext $client): bool {
                $this->codesChecked[] = $code;

                return $code === self::GOOD_CODE;
            },
            new FixedClock(new \DateTimeImmutable('2026-12-11T09:00:00Z')),
            $trail,
        );
    }

    /** @param array<string, mixed> $overrides */
    private function act(string $action, array $overrides = [], string $staffId = self::OPERATOR): StaffJobAction
    {
        return $this->service()->act($staffId, AuditFixtures::client(), [...['job_id' => self::JOB, 'action' => $action, 'confirm_not_registered' => false, 'code' => self::GOOD_CODE], ...$overrides]);
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (StaffJobActionRefused $e) {
            return $e->reason;
        }
        self::fail('Expected a refusal.');
    }

    public function testARetryQueuesTheJobWithFreshAttemptsAndIsAudited(): void
    {
        self::assertSame(StaffJobAction::Retry, $this->act('retry'));

        $job = $this->jobs->jobs[self::JOB];
        self::assertSame([JobState::Queued, 0, false], [$job['state'], $job['attempts'], $job['uncertain']]);
        self::assertSame(['job' => self::JOB, 'event' => 'staff_action', 'attempt' => 0, 'code' => 'retry'], $this->jobs->events[0]);
        $acted = array_values(array_filter($this->audit->events, static fn ($e): bool => $e->type === AuditEventType::PROVISIONING_JOB_ACTION));
        self::assertCount(1, $acted);
        self::assertSame(['actor' => self::OPERATOR, 'order' => self::ORDER, 'job' => self::JOB, 'action' => 'retry', 'was_code' => 'writes_disabled', 'uncertain' => false], $acted[0]->details);
        self::assertSame(self::ACCOUNT, $acted[0]->accountId);
    }

    public function testARetryKeepsAnUncertainJobUncertain(): void
    {
        // PV-27, PV-T17: the worker will only look the domain up.
        $this->waiting('worker_lost', true);
        $this->act('retry');

        self::assertTrue($this->jobs->jobs[self::JOB]['uncertain']);
    }

    public function testApprovingThePriceMarksOnlyAHeldJob(): void
    {
        self::assertSame(StaffJobActionRefused::NOT_ALLOWED, $this->refusal(fn () => $this->act('approve_price')));
        self::assertSame(JobState::NeedsStaff, $this->jobs->jobs[self::JOB]['state']);

        $this->waiting('loss_hold', false);
        $this->act('approve_price');
        self::assertSame(JobState::Queued, $this->jobs->jobs[self::JOB]['state']);
        self::assertTrue($this->jobs->jobs[self::JOB]['approved'] ?? false);
        $claimed = $this->jobs->claim([JobKind::DomainRegister], new \DateTimeImmutable('2026-12-11T09:01:00Z'), 600);
        self::assertNotNull($claimed);
        self::assertTrue($claimed->lossApproved, 'the worker sees the approval (PV-28)');
    }

    public function testRegisteringAgainNeedsAnUncertainJobAndTheStatedCheck(): void
    {
        self::assertSame(StaffJobActionRefused::NOT_ALLOWED, $this->refusal(fn () => $this->act('register_again', ['confirm_not_registered' => true])));

        $this->waiting('registration_unconfirmed', true);
        self::assertSame(StaffJobActionRefused::CONFIRM_REQUIRED, $this->refusal(fn () => $this->act('register_again')));
        self::assertTrue($this->jobs->jobs[self::JOB]['uncertain']);

        $this->act('register_again', ['confirm_not_registered' => true]);
        self::assertSame([JobState::Queued, false], [$this->jobs->jobs[self::JOB]['state'], $this->jobs->jobs[self::JOB]['uncertain']]);
    }

    public function testGivingUpFailsTheJobAndFinishesTheOrder(): void
    {
        $this->act('give_up');

        self::assertSame([JobState::Failed, 'staff_gave_up'], [$this->jobs->jobs[self::JOB]['state'], $this->jobs->jobs[self::JOB]['code']]);
        self::assertSame(OrderStatus::Failed, $this->jobs->orders[self::ORDER]['status'], 'PV-11 roll-up');
    }

    public function testGivingUpAnUncertainJobNeedsTheStatedCheck(): void
    {
        // PV-30, PV-T17: a failed line is refunded, and money may have been spent.
        $this->waiting('worker_lost', true);
        self::assertSame(StaffJobActionRefused::CONFIRM_REQUIRED, $this->refusal(fn () => $this->act('give_up')));
        self::assertSame(JobState::NeedsStaff, $this->jobs->jobs[self::JOB]['state']);
        self::assertSame(OrderStatus::Fulfilling, $this->jobs->orders[self::ORDER]['status']);

        $this->act('give_up', ['confirm_not_registered' => true]);
        self::assertSame(JobState::Failed, $this->jobs->jobs[self::JOB]['state']);
    }

    public function testAJobThatIsNoLongerWaitingIsLeftAlone(): void
    {
        // PV-26, PV-T18: another member or the worker got there first.
        $this->act('retry');
        self::assertSame(StaffJobActionRefused::JOB_NOT_WAITING, $this->refusal(fn () => $this->act('give_up')));
        self::assertSame(JobState::Queued, $this->jobs->jobs[self::JOB]['state']);
        self::assertSame(StaffJobActionRefused::JOB_NOT_FOUND, $this->refusal(fn () => $this->act('retry', ['job_id' => 'f0000000000000000000000000000000'])));
    }

    public function testMembersWithoutTheProvisioningRoleAreRefusedBeforeAnything(): void
    {
        try {
            $this->act('retry', staffId: self::BILLING);
            self::fail('Expected a permission refusal.');
        } catch (StaffPermissionDenied) {
        }
        self::assertSame(JobState::NeedsStaff, $this->jobs->jobs[self::JOB]['state']);
        self::assertSame([], $this->codesChecked);
    }

    public function testAWrongCodeChangesNothingAndIsAudited(): void
    {
        self::assertSame(StaffJobActionRefused::STEP_UP, $this->refusal(fn () => $this->act('give_up', ['code' => '000000'])));
        self::assertSame(JobState::NeedsStaff, $this->jobs->jobs[self::JOB]['state']);
        $refused = array_values(array_filter($this->audit->events, static fn ($e): bool => $e->type === AuditEventType::PROVISIONING_JOB_ACTION_REFUSED));
        self::assertSame(['actor' => self::OPERATOR, 'reason' => 'step_up_failed', 'job' => self::JOB, 'action' => 'give_up'], $refused[0]->details);
    }

    public function testAMalformedRequestNeverSpendsACode(): void
    {
        foreach ([['action' => 'delete'], ['job_id' => 'nope'], ['confirm_not_registered' => 'yes'], ['extra' => 'x']] as $overrides) {
            self::assertSame(StaffJobActionRefused::INVALID, $this->refusal(fn () => $this->act('retry', $overrides)));
        }
        self::assertSame([], $this->codesChecked);
    }

    /** @param array<string, mixed> $overrides */
    private function makePrivate(array $overrides = [], string $staffId = self::OPERATOR): void
    {
        $this->service()->makePrivate($staffId, AuditFixtures::client(), [...['job_id' => self::JOB, 'reason' => 'Customer asked by email to keep details private', 'code' => self::GOOD_CODE], ...$overrides]);
    }

    public function testStaffSwitchAPublicLineToPrivateWithAReasonAndItIsAudited(): void
    {
        // PV-108 (2), PV-T71
        $this->makePrivate();

        $change = $this->jobs->privacyChanges[self::ORDER . ':1'];
        self::assertSame([self::OPERATOR, 'Customer asked by email to keep details private'], [$change['staff'], $change['reason']]);
        self::assertSame(['job' => self::JOB, 'event' => 'staff_action', 'attempt' => 0, 'code' => 'make_private'], $this->jobs->events[0]);
        self::assertSame(JobState::NeedsStaff, $this->jobs->jobs[self::JOB]['state'], 'staff then retry the job as usual');
        $made = array_values(array_filter($this->audit->events, static fn ($e): bool => $e->type === AuditEventType::PROVISIONING_LINE_MADE_PRIVATE));
        self::assertCount(1, $made);
        self::assertSame(['actor' => self::OPERATOR, 'order' => self::ORDER, 'job' => self::JOB, 'privacy' => 'private'], $made[0]->details);
        self::assertSame(self::ACCOUNT, $made[0]->accountId);

        self::assertSame(StaffJobActionRefused::ALREADY_PRIVATE, $this->refusal(fn () => $this->makePrivate()), 'one change per line');
    }

    public function testMakingALinePrivateIsRefusedWhereItCannotBeDoneSafely(): void
    {
        $this->jobs->lines[self::ORDER . ':1'] = ['registrar' => 'go54', 'privacy' => WhoisPrivacy::Public];
        self::assertSame(StaffJobActionRefused::PRIVACY_NOT_OFFERED, $this->refusal(fn () => $this->makePrivate()), 'PV-T70: go54 has no free privacy');

        $this->jobs->lines[self::ORDER . ':1'] = ['registrar' => 'namecheap', 'privacy' => WhoisPrivacy::Private];
        self::assertSame(StaffJobActionRefused::ALREADY_PRIVATE, $this->refusal(fn () => $this->makePrivate()));

        $this->jobs->lines[self::ORDER . ':1'] = ['registrar' => 'namecheap', 'privacy' => WhoisPrivacy::Public];
        $this->waiting('timeout', true);
        self::assertSame(StaffJobActionRefused::NOT_ALLOWED, $this->refusal(fn () => $this->makePrivate()), 'an uncertain attempt may have registered it public already');

        $this->waiting('writes_disabled', false);
        $this->jobs->jobs[self::JOB]['state'] = JobState::Succeeded;
        self::assertSame(StaffJobActionRefused::JOB_NOT_WAITING, $this->refusal(fn () => $this->makePrivate()), 'never after registration');

        self::assertSame([], $this->jobs->privacyChanges);
        self::assertSame([], $this->jobs->events);
        $refused = array_values(array_filter($this->audit->events, static fn ($e): bool => $e->type === AuditEventType::PROVISIONING_JOB_ACTION_REFUSED));
        self::assertCount(4, $refused);
        self::assertSame('make_private', $refused[0]->details['action'] ?? null);
    }

    public function testMakingALinePrivateNeedsTheRightShapeACodeAndThePermission(): void
    {
        foreach ([['reason' => ''], ['reason' => '   '], ['reason' => str_repeat('a', 501)], ['reason' => "two\nlines"], ['reason' => 5], ['job_id' => 'nope'], ['privacy' => 'public']] as $overrides) {
            $this->limiter = new ScriptedRateLimiter(); // every request counts towards the code-try limit
            self::assertSame(StaffJobActionRefused::INVALID, $this->refusal(fn () => $this->makePrivate($overrides)));
        }
        self::assertSame([], $this->codesChecked, 'a malformed request never spends a code');
        self::assertSame(StaffJobActionRefused::STEP_UP, $this->refusal(fn () => $this->makePrivate(['code' => '000000'])));

        $this->expectException(StaffPermissionDenied::class);
        $this->makePrivate([], self::BILLING);
    }

    public function testCodeTriesAreLimitedPerMember(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(StaffJobActionRefused::STEP_UP, $this->refusal(fn () => $this->act('retry', ['code' => '000000'])));
        }
        self::assertSame(StaffJobActionRefused::THROTTLED, $this->refusal(fn () => $this->act('retry')));
        self::assertCount(5, $this->codesChecked, 'the sixth try within 15 minutes is not checked');
    }
}
