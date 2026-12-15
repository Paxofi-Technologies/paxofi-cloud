<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Expiry;

use PaxofiCloud\Application\Domains\Expiry\DomainExpiryReminders;
use PaxofiCloud\Application\Domains\Expiry\DomainExpiryReminderStore;
use PaxofiCloud\Application\Domains\Expiry\ExpiringDomain;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Domains\ExpiryReminder;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md §4.27, PV-219 to PV-224; PV-T114. */
final class DomainExpiryRemindersTest extends TestCase
{
    private MutableClock $clock;
    private RecordingOutbox $outbox;
    private RecordingLogger $logger;
    /** @var list<ExpiringDomain> */
    private array $domains = [];
    /** @var array<string, true> domain|expiry|stage */
    private array $recorded = [];

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-02-22T12:00:00Z'));
        $this->outbox = new RecordingOutbox();
        $this->logger = new RecordingLogger();
    }

    private function reminders(): DomainExpiryReminders
    {
        $test = $this;
        $store = new class ($test) implements DomainExpiryReminderStore {
            public function __construct(private DomainExpiryRemindersTest $test)
            {
            }

            public function due(\DateTimeImmutable $now, int $limit): array
            {
                return $this->test->due($now);
            }

            public function record(ExpiringDomain $domain, string $stage, \DateTimeImmutable $now, ?\Closure $email): bool
            {
                return $this->test->record($domain, $stage, $email);
            }
        };

        return new DomainExpiryReminders($store, $this->outbox, $this->clock, $this->logger);
    }

    /** @return list<ExpiringDomain> the in-memory store: not yet recorded for the current stage */
    public function due(\DateTimeImmutable $now): array
    {
        return array_values(array_filter($this->domains, function (ExpiringDomain $d) use ($now): bool {
            $stage = ExpiryReminder::dueStage($d->expiresAt, $d->graceDays, $now);

            return $stage !== null && !isset($this->recorded[self::key($d, $stage)]);
        }));
    }

    /** @param (\Closure(): void)|null $email */
    public function record(ExpiringDomain $domain, string $stage, ?\Closure $email): bool
    {
        if (isset($this->recorded[self::key($domain, $stage)])) {
            return false;
        }
        $this->recorded[self::key($domain, $stage)] = true;
        if ($email !== null) {
            $email();
        }

        return true;
    }

    private static function key(ExpiringDomain $d, string $stage): string
    {
        return $d->domainId . '|' . $d->expiresAt->format('c') . '|' . $stage;
    }

    private function domain(string $id = 'd1', string $expires = '2027-03-01T12:00:00Z', ?string $email = 'ada@example.ng'): ExpiringDomain
    {
        return new ExpiringDomain($id, 'example.com.ng', new \DateTimeImmutable($expires), 30, $email, 'Ada Obi');
    }

    public function testEmailsTheOwnerTheCurrentStageOnce(): void
    {
        $this->domains = [$this->domain()];
        $reminders = $this->reminders();

        self::assertSame(1, $reminders->runOnce());
        self::assertCount(1, $this->outbox->queued);
        self::assertSame('ada@example.ng', $this->outbox->queued[0]['to']);
        self::assertSame(EmailTemplates::DOMAIN_EXPIRY_REMINDER, $this->outbox->queued[0]['template']);
        self::assertSame([
            'name' => 'Ada Obi',
            'domain' => 'example.com.ng',
            'stage' => ExpiryReminder::D7,
            'expires_at' => '2027-03-01T12:00:00Z',
            'grace_days' => '30',
        ], $this->outbox->queued[0]['parameters']);

        // PV-T114: an hour later nothing new is due.
        $this->clock->advance('+1 hour');
        self::assertSame(0, $reminders->runOnce());
        self::assertCount(1, $this->outbox->queued);
    }

    public function testRunsAtMostEveryFifteenMinutes(): void
    {
        $reminders = $this->reminders();
        self::assertSame(0, $reminders->runOnce());
        $this->domains = [$this->domain()];

        $this->clock->advance('+14 minutes');
        self::assertSame(0, $reminders->runOnce(), 'PV-224: not yet');
        $this->clock->advance('+1 minute');
        self::assertSame(1, $reminders->runOnce());
    }

    public function testTheNextStageFollowsAndARenewalStartsAFreshSet(): void
    {
        $this->domains = [$this->domain()];
        $reminders = $this->reminders();
        $reminders->runOnce();

        $this->clock->advance('+6 days');
        self::assertSame(1, $reminders->runOnce());
        self::assertSame(ExpiryReminder::D1, $this->outbox->queued[1]['parameters']['stage']);

        // Renewed for a year: nothing is due until 60 days before the new expiry.
        $this->domains = [$this->domain(expires: '2028-03-01T12:00:00Z')];
        $this->clock->advance('+1 day');
        self::assertSame(0, $reminders->runOnce());
        self::assertCount(2, $this->outbox->queued);
    }

    public function testWithoutAnOwnerTheStageIsRecordedAndLoggedButNotEmailed(): void
    {
        $this->domains = [$this->domain('d1', email: null), $this->domain('d2', email: 'not an address')];

        self::assertSame(2, $this->reminders()->runOnce());
        self::assertSame([], $this->outbox->queued);
        self::assertCount(2, $this->logger->records);
        self::assertSame('domains.expiry_reminder_no_recipient', $this->logger->records[0]['message']);
        self::assertSame(['domain_id' => 'd1', 'stage' => ExpiryReminder::D7], $this->logger->records[0]['context'], 'PV-222: the domain ID only');
    }

    public function testAStageAlreadyRecordedElsewhereSendsNothing(): void
    {
        $domain = $this->domain();
        // Another worker recorded it between our read and our write.
        $store = new class ($domain) implements DomainExpiryReminderStore {
            public function __construct(private ExpiringDomain $domain)
            {
            }

            public function due(\DateTimeImmutable $now, int $limit): array
            {
                return [$this->domain];
            }

            public function record(ExpiringDomain $domain, string $stage, \DateTimeImmutable $now, ?\Closure $email): bool
            {
                return false;
            }
        };

        self::assertSame(0, (new DomainExpiryReminders($store, $this->outbox, $this->clock))->runOnce());
        self::assertSame([], $this->outbox->queued);
    }

    public function testADomainPastGraceIsNeverEmailedEvenIfTheStoreReturnsIt(): void
    {
        $store = new class ($this->domain(expires: '2026-12-01T00:00:00Z')) implements DomainExpiryReminderStore {
            public int $records = 0;

            public function __construct(private ExpiringDomain $domain)
            {
            }

            public function due(\DateTimeImmutable $now, int $limit): array
            {
                return [$this->domain];
            }

            public function record(ExpiringDomain $domain, string $stage, \DateTimeImmutable $now, ?\Closure $email): bool
            {
                $this->records++;

                return true;
            }
        };

        self::assertSame(0, (new DomainExpiryReminders($store, $this->outbox, $this->clock))->runOnce(), 'PV-226: the stage is decided again here');
        self::assertSame(0, $store->records);
    }
}
