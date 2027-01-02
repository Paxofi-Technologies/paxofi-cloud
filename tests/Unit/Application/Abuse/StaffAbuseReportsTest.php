<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Abuse;

use PaxofiCloud\Application\Abuse\AbuseCaseRefused;
use PaxofiCloud\Application\Abuse\AbuseEmails;
use PaxofiCloud\Application\Abuse\AbuseReport;
use PaxofiCloud\Application\Abuse\AbuseWatch;
use PaxofiCloud\Application\Abuse\StaffAbuseReports;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Abuse\AbuseResult;
use PaxofiCloud\Domain\Abuse\AbuseState;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryAbuseReportStore;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-ABUSE-REPORTS.md, the staff side and the mail worker's checks (AB-T8, AB-T9, AB-T10). */
final class StaffAbuseReportsTest extends TestCase
{
    private const string BOLA = 'b1000000000000000000000000000001';
    private const string CHIKA = 'c1000000000000000000000000000001';
    private const string SUPPORT = 'd1000000000000000000000000000001';
    private const string MANAGER = 'e1000000000000000000000000000001';
    private const array REPORT = ['kind' => 'spam', 'address' => 'spam@shop.evil.example', 'details' => 'SECRET WORDS', 'name' => 'Registrar', 'email' => 'desk@example.test'];

    private InMemoryAbuseReportStore $store;
    private RecordingOutbox $outbox;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private StaffAbuseReports $staff;
    private AbuseWatch $watch;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-01-13T09:00:00Z'));
        $this->store = new InMemoryAbuseReportStore();
        $directory = new InMemoryStaffDirectory();
        foreach ([self::BOLA => StaffRole::Abuse, self::CHIKA => StaffRole::Abuse, self::SUPPORT => StaffRole::Support, self::MANAGER => StaffRole::SecurityAdmin] as $id => $role) {
            $directory->add($id, 'active', $role);
            $directory->profiles[$id] = ['email' => $id[0] . '@example.test', 'full_name' => 'Member ' . $id[0]];
        }
        $this->outbox = new RecordingOutbox();
        $this->audit = new InMemoryAuditLog();
        $trail = AuditFixtures::trail($this->audit);
        $limiter = new ScriptedRateLimiter();
        $emails = new AbuseEmails($directory, $this->outbox, $limiter);
        $this->staff = new StaffAbuseReports($this->store, $emails, new StaffAuthorizer($directory, $trail), new ImmediateTransactions(), $limiter, $this->clock, $trail);
        $this->watch = new AbuseWatch($this->store, $emails, new ImmediateTransactions(), $this->clock, new RecordingLogger());
    }

    private function reason(\Closure $action): string
    {
        try {
            $action();
        } catch (AbuseCaseRefused $e) {
            return $e->reason . json_encode($e->errors, JSON_THROW_ON_ERROR);
        }

        return 'accepted';
    }

    private function enter(): AbuseReport
    {
        return $this->store->reports[$this->staff->enter(self::BOLA, AuditFixtures::client(), self::REPORT)];
    }

    public function testEveryMethodNeedsThePermission(): void
    {
        $id = $this->enter()->id;
        $client = AuditFixtures::client();
        $denied = 0;
        foreach ([
            fn () => $this->staff->list(self::SUPPORT, $client, []),
            fn () => $this->staff->detail(self::SUPPORT, $client, $id),
            fn () => $this->staff->enter(self::SUPPORT, $client, self::REPORT),
            fn () => $this->staff->take(self::SUPPORT, $client, $id),
            fn () => $this->staff->close(self::SUPPORT, $client, ['id' => $id, 'result' => 'acted', 'note' => 'x']),
        ] as $action) {
            try {
                $action();
            } catch (StaffPermissionDenied) {
                ++$denied;
            }
        }
        self::assertSame(5, $denied);
        self::assertSame(AbuseState::Open, $this->store->reports[$id]->state);
    }

    public function testAReportFromEntryToClosing(): void
    {
        $client = AuditFixtures::client();
        $report = $this->enter();
        self::assertSame([self::BOLA, 'shop.evil.example'], [$report->enteredBy, $report->host]);
        // The team hears; the sender of the email gets no receipt (AB-13).
        self::assertSame(['b@example.test', 'c@example.test'], array_column($this->outbox->queued, 'to'));

        $this->clock->advance('+60 seconds');
        $this->staff->take(self::CHIKA, $client, $report->id);
        $this->staff->close(self::BOLA, $client, ['id' => $report->id, 'result' => 'not_ours', 'note' => 'With another company.']);
        $closed = $this->store->reports[$report->id];
        self::assertSame([AbuseState::Closed, self::CHIKA, self::BOLA, AbuseResult::NotOurs, 'With another company.'], [$closed->state, $closed->takenBy, $closed->closedBy, $closed->result, $closed->note]);
        self::assertSame('report_closed[]', $this->reason(fn () => $this->staff->take(self::CHIKA, $client, $report->id)));
        self::assertSame('report_closed[]', $this->reason(fn () => $this->staff->close(self::CHIKA, $client, ['id' => $report->id, 'result' => 'acted', 'note' => 'x'])));

        $detail = $this->staff->detail(self::BOLA, $client, $report->id);
        self::assertIsArray($detail['report']);
        self::assertSame(['Member b', 'Member c', 'Member b', 'not_ours'], [$detail['report']['entered_by'], $detail['report']['taken_by'], $detail['report']['closed_by'], $detail['report']['result']]);
        self::assertSame([['shop.evil.example', 'evil.example']], $this->store->asked);
        self::assertSame([AuditEventType::ABUSE_REPORT_RECEIVED, AuditEventType::ABUSE_REPORT_TAKEN, AuditEventType::ABUSE_REPORT_CLOSED, AuditEventType::ABUSE_REPORT_VIEWED], $this->audit->types());
        self::assertSame(['actor' => self::BOLA, 'report' => $report->id, 'result' => 'not_ours'], $this->audit->events[2]->details);
        self::assertDoesNotMatchRegularExpression('/SECRET|evil|another company|desk@/', json_encode([$this->audit->events, $this->outbox->queued], JSON_THROW_ON_ERROR));
    }

    public function testClosingNeedsAResultAndANote(): void
    {
        $id = $this->enter()->id;
        $client = AuditFixtures::client();
        self::assertSame('validation_failed{"result":"required","note":"required"}', $this->reason(fn () => $this->staff->close(self::BOLA, $client, ['id' => $id])));
        self::assertSame('validation_failed{"note":"required"}', $this->reason(fn () => $this->staff->close(self::BOLA, $client, ['id' => $id, 'result' => 'acted', 'note' => ' '])));
        self::assertSame('report_not_found[]', $this->reason(fn () => $this->staff->detail(self::BOLA, $client, str_repeat('0', 32))));
        self::assertSame('report_not_found[]', $this->reason(fn () => $this->staff->take(self::BOLA, $client, ['x'])));
        self::assertSame('validation_failed{"email":"invalid"}', $this->reason(fn () => $this->staff->enter(self::BOLA, $client, ['email' => 'x'] + self::REPORT)));
        self::assertSame('validation_failed[]', $this->reason(fn () => $this->staff->list(self::BOLA, $client, ['state' => 'x'])));
        self::assertSame('validation_failed[]', $this->reason(fn () => $this->staff->list(self::BOLA, $client, ['page' => '0'])));
        // Closing one that nobody took also says who dealt with it.
        $this->staff->close(self::BOLA, $client, ['id' => $id, 'result' => 'acted', 'note' => 'Stopped.']);
        self::assertSame(self::BOLA, $this->store->reports[$id]->takenBy);
    }

    public function testTheListShowsWhatIsLate(): void
    {
        $this->enter();
        $this->clock->advance('+86400 seconds');
        $list = $this->staff->list(self::BOLA, AuditFixtures::client(), []);
        self::assertSame(['open' => 1, 'taken' => 0, 'overdue' => 1], $list['counts']);
        self::assertIsArray($list['reports']);
        self::assertSame([true], array_column($list['reports'], 'overdue'));
        self::assertFalse($list['more']);
    }

    public function testStaffHearOnceForAllThatWereMissed(): void
    {
        $taken = $this->enter();
        $this->staff->take(self::BOLA, AuditFixtures::client(), $taken->id);
        $this->enter();
        $this->enter();
        $this->outbox->queued = [];
        self::assertSame(0, $this->watch->checkTargets());
        $this->clock->advance('+86400 seconds');
        self::assertSame(2, $this->watch->checkTargets());
        self::assertSame(0, $this->watch->checkTargets());
        self::assertSame(['b@example.test', 'c@example.test', 'e@example.test'], array_column($this->outbox->queued, 'to'));
        self::assertSame(['name' => 'Member b', 'event' => 'missed', 'number' => '2'], $this->outbox->queued[0]['parameters']);
    }

    public function testClosedReportsAreDeletedAfterThreeYears(): void
    {
        $open = $this->enter();
        $closed = $this->enter();
        $this->staff->close(self::BOLA, AuditFixtures::client(), ['id' => $closed->id, 'result' => 'acted', 'note' => 'x']);
        $this->clock->advance('+1094 days');
        self::assertSame(0, $this->watch->deleteOld());
        $this->clock->advance('+3 days');
        self::assertSame(1, $this->watch->deleteOld());
        self::assertSame([$open->id], array_keys($this->store->reports));
    }
}
