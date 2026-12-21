<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Verification;

use PaxofiCloud\Application\Domains\Verification\RegistrantVerificationReminders;
use PaxofiCloud\Application\Domains\Verification\UnverifiedDomain;
use PaxofiCloud\Application\Domains\Verification\VerificationReminderStore;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PHPUnit\Framework\TestCase;

/** Registrant verification reminders (THREAT-MODEL-PROVISIONING.md PV-329, PV-330, PV-333; PV-T158). */
final class RegistrantVerificationRemindersTest extends TestCase
{
    private const string DOMAIN = 'f1000000000000000000000000000001';

    private RecordingOutbox $outbox;
    private MutableClock $clock;
    private RecordingLogger $logger;
    /** @var list<UnverifiedDomain> */
    private array $due = [];
    /** @var array<string, true> domain|started|stage */
    private array $recorded = [];

    protected function setUp(): void
    {
        $this->outbox = new RecordingOutbox();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-22T10:00:00Z'));
        $this->logger = new RecordingLogger();
    }

    private function reminders(): RegistrantVerificationReminders
    {
        $test = $this;
        $store = new class ($test) implements VerificationReminderStore {
            public function __construct(private RegistrantVerificationRemindersTest $test)
            {
            }

            public function due(\DateTimeImmutable $now, int $limit): array
            {
                return $this->test->dueDomains();
            }

            public function record(UnverifiedDomain $domain, string $stage, \DateTimeImmutable $now, ?\Closure $email): bool
            {
                return $this->test->recordStage($domain, $stage, $email);
            }
        };

        return new RegistrantVerificationReminders($store, $this->outbox, $this->clock, $this->logger);
    }

    /** @return list<UnverifiedDomain> */
    public function dueDomains(): array
    {
        return $this->due;
    }

    public function recordStage(UnverifiedDomain $domain, string $stage, ?\Closure $email): bool
    {
        $key = $domain->domainId . '|' . $domain->startedAt->format('U') . '|' . $stage;
        if (isset($this->recorded[$key])) {
            return false;
        }
        $this->recorded[$key] = true;
        if ($email !== null) {
            $email();
        }

        return true;
    }

    private function domain(string $startedAt, string $name = 'example.com', ?string $owner = 'owner@example.com'): UnverifiedDomain
    {
        return new UnverifiedDomain(self::DOMAIN, $name, 'namecheap', new \DateTimeImmutable($startedAt), $owner, 'Ada Owner');
    }

    public function testTheStageIsDay1ThenDay7AndNothingAfterTheDeadline(): void
    {
        $start = new \DateTimeImmutable('2026-12-01T10:00:00Z');

        self::assertNull(RegistrantVerificationReminders::dueStage($start, $start->modify('+23 hours')));
        self::assertSame('d1', RegistrantVerificationReminders::dueStage($start, $start->modify('+1 day')));
        self::assertSame('d1', RegistrantVerificationReminders::dueStage($start, $start->modify('+6 days 23 hours')));
        self::assertSame('d7', RegistrantVerificationReminders::dueStage($start, $start->modify('+7 days')));
        self::assertSame('d7', RegistrantVerificationReminders::dueStage($start, $start->modify('+14 days 23 hours')));
        self::assertNull(RegistrantVerificationReminders::dueStage($start, $start->modify('+15 days')), 'ICANN: 15 days to confirm');
        self::assertEquals($start->modify('+15 days'), RegistrantVerificationReminders::deadline($start));
    }

    public function testTheOwnerIsRemindedOncePerStageWithTheRegistrarAndTheDeadline(): void
    {
        $this->due = [$this->domain('2026-12-21T09:00:00Z')];

        self::assertSame(1, $this->reminders()->runOnce());

        self::assertCount(1, $this->outbox->queued);
        $mail = $this->outbox->queued[0];
        self::assertSame(EmailTemplates::DOMAIN_VERIFICATION_REMINDER, $mail['template']);
        self::assertSame('owner@example.com', $mail['to']);
        self::assertSame(['name' => 'Ada Owner', 'domain' => 'example.com', 'registrar' => 'namecheap', 'stage' => 'd1', 'deadline' => '2027-01-05T09:00:00Z'], $mail['parameters']);

        $this->clock->advance('+16 minutes');
        self::assertSame(0, $this->reminders()->runOnce(), 'the same stage is never emailed twice');
        self::assertCount(1, $this->outbox->queued);
    }

    public function testNgNamesAreNeverReminded(): void
    {
        $this->due = [$this->domain('2026-12-21T09:00:00Z', 'shop.com.ng'), $this->domain('2026-12-21T09:00:00Z', 'brand.NG')];

        self::assertSame(0, $this->reminders()->runOnce());
        self::assertSame([], $this->outbox->queued);
    }

    public function testAStageIsRecordedWithoutAnEmailWhenThereIsNoOwner(): void
    {
        $this->due = [$this->domain('2026-12-14T09:00:00Z', owner: null)];

        self::assertSame(1, $this->reminders()->runOnce());
        self::assertSame([], $this->outbox->queued);
        self::assertSame('domains.verification_reminder_no_recipient', $this->logger->records[0]['message'] ?? null);
        self::assertSame(['domain_id' => self::DOMAIN, 'stage' => 'd7'], $this->logger->records[0]['context'] ?? null);
    }

    public function testItRunsAtMostEvery15Minutes(): void
    {
        $this->due = [$this->domain('2026-12-21T09:00:00Z')];
        $reminders = $this->reminders();
        self::assertSame(1, $reminders->runOnce());
        $this->due = [new UnverifiedDomain('f2000000000000000000000000000002', 'other.com', 'dynadot', new \DateTimeImmutable('2026-12-21T09:00:00Z'), 'owner@example.com', 'Ada')];

        $this->clock->advance('+10 minutes');
        self::assertSame(0, $reminders->runOnce());
        $this->clock->advance('+6 minutes');
        self::assertSame(1, $reminders->runOnce());
    }

    /** §4.38, PV-330: after a contact change the registrant's own address is reminded too, once even if it is the owner's. */
    public function testTheRegistrantAddressOfAContactChangeIsRemindedToo(): void
    {
        $this->due = [new UnverifiedDomain(self::DOMAIN, 'example.com', 'namecheap', new \DateTimeImmutable('2026-12-21T09:00:00Z'), 'owner@example.com', 'Ada Owner', 'new@example.org', 'Bola Registrant')];
        $this->reminders()->runOnce();

        self::assertSame(['owner@example.com', 'new@example.org'], array_column($this->outbox->queued, 'to'));
        self::assertSame(['Ada Owner', 'Bola Registrant'], array_map(static fn (array $q): string => (string) $q['parameters']['name'], $this->outbox->queued));

        $this->outbox->queued = [];
        $this->recorded = [];
        $this->due = [new UnverifiedDomain(self::DOMAIN, 'example.com', 'namecheap', new \DateTimeImmutable('2026-12-21T09:00:00Z'), 'owner@example.com', 'Ada Owner', 'OWNER@example.com', 'Ada')];
        $this->reminders()->runOnce();
        self::assertCount(1, $this->outbox->queued, 'one email per address');

        $this->outbox->queued = [];
        $this->recorded = [];
        $this->due = [new UnverifiedDomain(self::DOMAIN, 'example.com', 'namecheap', new \DateTimeImmutable('2026-12-21T09:00:00Z'), null, '', 'new@example.org', 'Bola')];
        $this->reminders()->runOnce();
        self::assertSame(['new@example.org'], array_column($this->outbox->queued, 'to'), 'no owner: the registrant is still told');
    }
}
