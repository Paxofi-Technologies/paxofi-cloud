<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Abuse;

use PaxofiCloud\Application\Abuse\AbuseEmails;
use PaxofiCloud\Application\Abuse\AbuseReportRefused;
use PaxofiCloud\Application\Abuse\AbuseReports;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\HumanCheck;
use PaxofiCloud\Application\Identity\Challenge\ChallengeGate;
use PaxofiCloud\Application\Identity\Challenge\ChallengeRequired;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedSwitchReader;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryAbuseReportStore;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedHumanVerification;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-ABUSE-REPORTS.md, the public form (AB-T1, AB-T2, AB-T3). */
final class AbuseReportsTest extends TestCase
{
    private const array REPORT = ['kind' => 'phishing', 'address' => 'https://login.evil.example/bank', 'details' => "It copies my bank.\nSECRET WORDS", 'name' => 'Ada SECRET', 'email' => 'ada@example.test'];

    private InMemoryAbuseReportStore $store;
    private InMemoryStaffDirectory $directory;
    private RecordingOutbox $outbox;
    private InMemoryAuditLog $audit;
    private FixedSwitchReader $switches;
    private ScriptedRateLimiter $limiter;

    protected function setUp(): void
    {
        $this->store = new InMemoryAbuseReportStore();
        $this->directory = new InMemoryStaffDirectory();
        foreach (['b1' => StaffRole::Abuse, 'b2' => StaffRole::SecurityAdmin, 'b3' => StaffRole::Support] as $id => $role) {
            $this->directory->add($id, 'active', $role);
            $this->directory->profiles[$id] = ['email' => $role->value . '@example.test', 'full_name' => ucfirst($role->value)];
        }
        $this->outbox = new RecordingOutbox();
        $this->audit = new InMemoryAuditLog();
        $this->switches = new FixedSwitchReader(OperatingSwitch::AbuseForm);
        $this->limiter = new ScriptedRateLimiter();
    }

    private function form(?ScriptedHumanVerification $check = null): AbuseReports
    {
        $gate = new ChallengeGate($check ?? new \PaxofiCloud\Integration\Security\DisabledHumanVerification());

        return new AbuseReports($this->store, new AbuseEmails($this->directory, $this->outbox, $this->limiter), $this->switches, $gate, new ImmediateTransactions(), $this->limiter, new MutableClock(new \DateTimeImmutable('2027-01-09T23:00:00Z')), AuditFixtures::trail($this->audit));
    }

    /** @param array<string, mixed> $data */
    private function refusal(array $data, string $ip = '198.18.0.1'): AbuseReportRefused
    {
        try {
            $this->form()->report($data, AuditFixtures::client($ip));
        } catch (AbuseReportRefused $e) {
            return $e;
        }
        self::fail('The report was accepted.');
    }

    public function testAReportIsKeptAndTheEmailsHoldNothingOfIt(): void
    {
        $reference = $this->form()->report(self::REPORT, AuditFixtures::client());

        self::assertMatchesRegularExpression('/^A-[2-9A-Z]{8}$/', $reference);
        $report = array_values($this->store->reports)[0];
        self::assertSame([$reference, 'login.evil.example', self::REPORT['details'], null], [$report->reference, $report->host, $report->details, $report->enteredBy]);
        // One hour, also on a Saturday night.
        self::assertSame('2027-01-10T00:00:00+00:00', $report->dueAt->format(DATE_ATOM));
        self::assertSame([['ada@example.test', 'abuse-receipt'], ['abuse@example.test', 'abuse-staff']], array_map(static fn (array $q): array => [$q['to'], $q['template']], $this->outbox->queued));
        self::assertSame(['reference' => $reference], $this->outbox->queued[0]['parameters']);
        $written = json_encode([$this->outbox->queued, $this->audit->events], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('SECRET', $written);
        self::assertStringNotContainsString('evil', $written);
        self::assertSame([AuditEventType::ABUSE_REPORT_RECEIVED], $this->audit->types());
    }

    public function testWithNobodyInTheRoleTheManagersHear(): void
    {
        $this->directory->members['b1'] = 'disabled';
        $this->form()->report(self::REPORT, AuditFixtures::client());
        self::assertSame('security_admin@example.test', $this->outbox->queued[1]['to']);
    }

    public function testOffMeansNothingIsKept(): void
    {
        $this->switches->on = [];
        self::assertFalse($this->form()->open());
        self::assertSame([409, 'abuse_form_closed'], [$this->refusal(self::REPORT)->status(), $this->refusal(self::REPORT)->reason]);
        self::assertSame([], $this->store->reports);
    }

    public function testWhatIsWrongIsNamedByField(): void
    {
        self::assertSame(['kind' => 'required', 'address' => 'required', 'details' => 'required', 'name' => 'required', 'email' => 'invalid'], $this->refusal([])->errors);
        foreach ([
            ['address', 'my neighbour is bad', 'invalid'],
            ['address', 'nonsense', 'invalid'],
            ['address', "https://a.example/\u{202E}x", 'invalid'],
            ['address', 'https://a.example/' . str_repeat('a', 1000), 'too_long'],
            ['details', str_repeat('a', 5001), 'too_long'],
            ['details', "a\0b", 'invalid'],
            ['name', "Ada\nBcc: x@example.test", 'invalid'],
            ['email', "ada@example.test\nBcc: x@example.test", 'invalid'],
            ['email', ['x'], 'invalid'],
            ['kind', 'nonsense', 'required'],
        ] as [$field, $value, $problem]) {
            self::assertSame([$field => $problem], $this->refusal([$field => $value] + self::REPORT)->errors);
        }
        self::assertSame([], $this->store->reports);
        // An address with a long number in it is not a card number.
        $this->form()->report(['address' => 'https://a.example/4111111111111111'] + self::REPORT, AuditFixtures::client());
        self::assertCount(1, $this->store->reports);
    }

    public function testAVisitorAndAnEmailAddressHaveALimit(): void
    {
        for ($i = 0; $i < AbuseReports::PER_VISITOR_HOUR; ++$i) {
            $this->form()->report(['email' => "a{$i}@example.test"] + self::REPORT, AuditFixtures::client('198.18.0.1'));
        }
        self::assertSame([429, 3600], [$this->refusal(self::REPORT)->status(), $this->refusal(self::REPORT)->retryAfter]);
        for ($i = 2; $i < AbuseReports::PER_EMAIL_DAY; ++$i) {
            $this->form()->report(self::REPORT, AuditFixtures::client('198.18.1.' . $i));
        }
        self::assertSame(86400, $this->refusal(self::REPORT, '198.18.2.1')->retryAfter);
    }

    public function testReceiptsAndStaffEmailsStopBeforeTheReportsDo(): void
    {
        for ($i = 0; $i < 24; ++$i) {
            $this->form()->report(['email' => $i < 5 ? 'victim@example.test' : "a{$i}@example.test"] + self::REPORT, AuditFixtures::client('198.18.3.' . $i));
        }
        self::assertCount(24, $this->store->reports);
        $sent = array_count_values(array_map(static fn (array $q): string => $q['to'], $this->outbox->queued));
        self::assertSame([AbuseEmails::RECEIPTS_PER_ADDRESS, AbuseEmails::STAFF_PER_HOUR], [$sent['victim@example.test'], $sent['abuse@example.test']]);
        $this->limiter->hits['abuse:receipts'] = AbuseEmails::RECEIPTS_PER_DAY;
        $before = count($this->outbox->queued);
        $this->form()->report(['email' => 'new@example.test'] + self::REPORT, AuditFixtures::client('198.18.4.1'));
        self::assertCount($before, $this->outbox->queued);
    }

    public function testTheBotCheckComesBeforeAnythingIsKept(): void
    {
        $this->expectException(ChallengeRequired::class);
        try {
            $this->form(new ScriptedHumanVerification(HumanCheck::Failed))->report(self::REPORT, AuditFixtures::client());
        } finally {
            self::assertSame([], $this->store->reports);
            self::assertSame([], $this->outbox->queued);
        }
    }
}
