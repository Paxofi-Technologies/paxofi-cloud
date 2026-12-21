<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Abuse;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Domains\Abuse\DomainAbuseHoldRefused;
use PaxofiCloud\Application\Domains\Abuse\DomainAbuseHolds;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainAbuseHoldStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/**
 * Abuse holds (THREAT-MODEL-PROVISIONING.md PV-336 to PV-340; PV-T156, PV-T157).
 */
final class DomainAbuseHoldsTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string ABUSE = 'b1000000000000000000000000000001';
    private const string ABUSE_TWO = 'b3000000000000000000000000000003';
    private const string OPERATOR = 'b2000000000000000000000000000002';
    private const string GOOD_CODE = '123456';
    private const string REASON = 'Registrar abuse desk report: phishing page at /login';

    private InMemoryDomainAbuseHoldStore $store;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private ScriptedRateLimiter $limiter;
    private RecordingOutbox $outbox;
    /** @var list<string> */
    private array $codesChecked = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryDomainAbuseHoldStore();
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com');
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-21T09:00:00Z'));
        $this->limiter = new ScriptedRateLimiter();
        $this->outbox = new RecordingOutbox();
    }

    private function holds(): DomainAbuseHolds
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::ABUSE, 'active', StaffRole::Abuse);
        $directory->add(self::ABUSE_TWO, 'active', StaffRole::Abuse);
        $directory->add(self::OPERATOR, 'active', StaffRole::ProvisioningOperator);
        $trail = AuditFixtures::trail($this->audit);

        return new DomainAbuseHolds(
            $this->store,
            new StaffAuthorizer($directory, $trail),
            $this->limiter,
            function (string $staffId, string $code, ClientContext $client): bool {
                $this->codesChecked[] = $code;

                return $code === self::GOOD_CODE;
            },
            $this->clock,
            $trail,
            $this->outbox,
            new RecordingLogger(),
        );
    }

    private function place(string $staff = self::ABUSE, string $category = 'phishing'): void
    {
        $this->holds()->place($staff, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'category' => $category, 'reason' => self::REASON, 'code' => self::GOOD_CODE]);
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (DomainAbuseHoldRefused $e) {
            return $e->reason;
        }
        self::fail('The request was not refused.');
    }

    public function testAbuseStaffPlaceAHoldWithACategoryAReasonAndTheirCode(): void
    {
        $hold = $this->holds()->place(self::ABUSE, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'category' => 'phishing', 'reason' => self::REASON, 'code' => self::GOOD_CODE]);

        self::assertSame('phishing', $hold->category);
        self::assertSame(self::REASON, $hold->reason);
        self::assertSame(self::ABUSE, $hold->placedBy);
        self::assertNull($hold->registrarHoldAt, 'PV-337: the registrar-side hold is recorded separately');
        $event = $this->audit->events[count($this->audit->events) - 1];
        self::assertSame(AuditEventType::DOMAIN_ABUSE_HOLD_PLACED, $event->type);
        self::assertSame(self::ACCOUNT, $event->accountId);
        self::assertSame(['actor' => self::ABUSE, 'domain' => self::DOMAIN, 'hold' => $hold->id, 'category' => 'phishing'], $event->details);
        self::assertStringNotContainsString('login', (string) json_encode($event->details), 'PV-340: never the written reason');
    }

    public function testTheOwnerIsEmailedTheCategoryButNeverTheReason(): void
    {
        $this->place();

        self::assertCount(1, $this->outbox->queued);
        $mail = $this->outbox->queued[0];
        self::assertSame(EmailTemplates::DOMAIN_ABUSE_HOLD, $mail['template']);
        self::assertSame('owner@example.com', $mail['to']);
        self::assertSame(['name' => 'Ada Owner', 'domain' => 'example.com', 'category' => 'phishing', 'outcome' => 'placed'], $mail['parameters']);
    }

    public function testOnlyStaffWithTheAbusePermissionCanPlaceAHold(): void
    {
        try {
            $this->place(self::OPERATOR);
            self::fail('An operator placed an abuse hold.');
        } catch (StaffPermissionDenied) {
        }
        self::assertSame([], $this->store->open);
    }

    public function testAMalformedRequestNeverSpendsACodeAndABadCodeIsRefused(): void
    {
        foreach ([
            ['domain_id' => self::DOMAIN, 'category' => 'rude', 'reason' => 'r', 'code' => self::GOOD_CODE],
            ['domain_id' => self::DOMAIN, 'category' => 'spam', 'reason' => '', 'code' => self::GOOD_CODE],
            ['domain_id' => self::DOMAIN, 'category' => 'spam', 'reason' => "line\nbreak", 'code' => self::GOOD_CODE],
            ['domain_id' => 'not-an-id', 'category' => 'spam', 'reason' => 'r', 'code' => self::GOOD_CODE],
            ['domain_id' => self::DOMAIN, 'category' => 'spam', 'reason' => 'r', 'code' => self::GOOD_CODE, 'extra' => 1],
        ] as $input) {
            self::assertSame('validation_failed', $this->refusal(fn () => $this->holds()->place(self::ABUSE, AuditFixtures::client(), $input)));
        }
        self::assertSame([], $this->codesChecked);
        $this->limiter = new ScriptedRateLimiter();
        self::assertSame('step_up_failed', $this->refusal(fn () => $this->holds()->place(self::ABUSE, AuditFixtures::client(), [
            'domain_id' => self::DOMAIN, 'category' => 'spam', 'reason' => 'r', 'code' => '000000',
        ])));
        self::assertSame([], $this->store->open);
        self::assertSame([], $this->outbox->queued);
    }

    public function testADomainHasOneOpenHoldAndAnUnknownDomainIsNotFound(): void
    {
        $this->place();
        self::assertSame('already_on_hold', $this->refusal(fn () => $this->place(self::ABUSE_TWO)));
        self::assertSame('domain_not_found', $this->refusal(fn () => $this->holds()->place(self::ABUSE, AuditFixtures::client(), [
            'domain_id' => 'f9000000000000000000000000000009', 'category' => 'spam', 'reason' => 'r', 'code' => self::GOOD_CODE,
        ])));
        $last = $this->audit->events[count($this->audit->events) - 1];
        self::assertSame(AuditEventType::DOMAIN_ABUSE_HOLD_REFUSED, $last->type);
        self::assertSame('domain_not_found', $last->details['reason'] ?? null);
    }

    public function testTheRegistrarSideHoldIsRecordedOnce(): void
    {
        $this->place();
        $this->clock->advance('+10 minutes');
        $hold = $this->holds()->recordRegistrarHold(self::ABUSE_TWO, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'code' => self::GOOD_CODE]);

        self::assertSame(self::ABUSE_TWO, $hold->registrarHoldBy);
        self::assertEquals($this->clock->now(), $hold->registrarHoldAt);
        self::assertSame(AuditEventType::DOMAIN_ABUSE_REGISTRAR_HOLD_RECORDED, $this->audit->events[count($this->audit->events) - 1]->type);
        self::assertSame('registrar_hold_recorded', $this->refusal(fn () => $this->holds()->recordRegistrarHold(self::ABUSE, AuditFixtures::client(), ['domain_id' => self::DOMAIN, 'code' => self::GOOD_CODE])));
    }

    public function testASecondPersonLiftsTheHoldAndTheOwnerHears(): void
    {
        $this->place();
        $release = ['domain_id' => self::DOMAIN, 'reason' => 'Page removed; registrar confirmed', 'code' => self::GOOD_CODE];

        self::assertSame('second_person_required', $this->refusal(fn () => $this->holds()->release(self::ABUSE, AuditFixtures::client(), $release)));
        self::assertNotSame([], $this->store->open, 'PV-338: the member who placed it cannot lift it');

        $this->holds()->release(self::ABUSE_TWO, AuditFixtures::client(), $release);

        self::assertSame([], $this->store->open);
        self::assertSame(self::ABUSE_TWO, $this->store->released[0]['by']);
        $event = $this->audit->events[count($this->audit->events) - 1];
        self::assertSame(AuditEventType::DOMAIN_ABUSE_HOLD_RELEASED, $event->type);
        self::assertArrayNotHasKey('reason', $event->details);
        self::assertSame('lifted', $this->outbox->queued[1]['parameters']['outcome'] ?? null);
        self::assertSame('not_on_hold', $this->refusal(fn () => $this->holds()->release(self::ABUSE_TWO, AuditFixtures::client(), $release)));
    }

    public function testAHoldStandsWhenTheOwnerCannotBeEmailed(): void
    {
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com', null, null);
        $this->place();

        self::assertNotSame([], $this->store->open);
        self::assertSame([], $this->outbox->queued);
    }

    public function testHoldActionsAreThrottled(): void
    {
        $this->limiter->hits['staff:abuse_hold:' . self::ABUSE] = DomainAbuseHolds::ACTIONS_PER_HOUR;
        self::assertSame('throttled', $this->refusal(fn () => $this->place()));
    }
}
