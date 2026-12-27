<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Email;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\EmailRetentionStore;
use PaxofiCloud\Application\Email\EmailRetention;
use PaxofiCloud\Application\Email\RetentionBatch;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedRetentionStore;
use PHPUnit\Framework\TestCase;

/** Email threat model E-16, M-27 to M-29. */
final class EmailRetentionTest extends TestCase
{
    private const string NOW = '2026-12-12 01:05:00 UTC';

    private InMemoryAuditLog $audit;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->audit = new InMemoryAuditLog();
        $this->logger = new RecordingLogger();
    }

    public function testCutoffsAreExactlyTheFixedPeriodsBeforeNow(): void
    {
        $store = new ScriptedRetentionStore([new RetentionBatch(0, 0)], [new RetentionBatch(0, 0)]);
        $this->retention($store)->run();

        self::assertSame(90, EmailRetention::SENT_DAYS);
        self::assertSame(90, EmailRetention::DEAD_DAYS);
        self::assertEquals([new \DateTimeImmutable('2026-09-13 01:05:00 UTC')], $store->sentCutoffs);
        self::assertEquals([new \DateTimeImmutable('2026-09-13 01:05:00 UTC')], $store->deadCutoffs);
    }

    public function testKeepsDeletingFullBatchesThenAuditsCountsOnly(): void
    {
        $full = EmailRetentionStore::BATCH_SIZE;
        $store = new ScriptedRetentionStore(
            [new RetentionBatch($full, 30), new RetentionBatch(7, 2)],
            [new RetentionBatch(3, 1)],
        );

        $run = $this->retention($store)->run();

        self::assertSame([$full + 7, 3, 33, true, false], [$run->sent, $run->dead, $run->events, $run->complete, $run->failed]);
        self::assertCount(2, $store->sentCutoffs);
        self::assertCount(1, $store->deadCutoffs);
        self::assertCount(1, $this->audit->events);
        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::EMAIL_RETENTION_PURGED, $event->type);
        self::assertSame(AuditEvent::SUCCESS, $event->outcome);
        self::assertNull($event->identityId);
        self::assertSame(
            ['sent' => $full + 7, 'dead' => 3, 'events' => 33, 'notices' => 0, 'complete' => true, 'sent_days' => 90, 'dead_days' => 90],
            $event->details,
        );
        self::assertSame('email.retention', $this->logger->records[0]['message']);
        self::assertSame(4, $this->logger->records[0]['context']['batches']);
    }

    public function testNothingDeletedIsLoggedButNotAudited(): void
    {
        $run = $this->retention(new ScriptedRetentionStore([new RetentionBatch(0, 0)], [new RetentionBatch(0, 0)]))->run();

        self::assertSame(0, $run->deleted());
        self::assertTrue($run->complete);
        self::assertSame([], $this->audit->events);
        self::assertSame('email.retention', $this->logger->records[0]['message']);
    }

    public function testStopsAtTheBatchCapAndReportsIncomplete(): void
    {
        $full = new RetentionBatch(EmailRetentionStore::BATCH_SIZE, 0);
        $store = new ScriptedRetentionStore(array_fill(0, EmailRetention::MAX_BATCHES + 5, $full), [new RetentionBatch(9, 0)]);

        $run = $this->retention($store)->run();

        self::assertCount(EmailRetention::MAX_BATCHES, $store->sentCutoffs, 'never more than the cap in one run');
        self::assertSame([], $store->deadCutoffs);
        self::assertSame(EmailRetention::MAX_BATCHES * EmailRetentionStore::BATCH_SIZE, $run->sent);
        self::assertFalse($run->complete);
        self::assertFalse($run->failed);
        self::assertFalse($this->audit->events[0]->details['complete']);
    }

    public function testAFailingBatchIsLoggedAndWhatWasDeletedIsAuditedAsFailure(): void
    {
        $store = new ScriptedRetentionStore([new RetentionBatch(EmailRetentionStore::BATCH_SIZE, 4)], [], failSentAfter: 1);

        $run = $this->retention($store)->run();

        self::assertTrue($run->failed);
        self::assertFalse($run->complete);
        self::assertSame(EmailRetentionStore::BATCH_SIZE, $run->sent);
        self::assertSame('email.retention_failed', $this->logger->records[0]['message']);
        self::assertSame(\RuntimeException::class, $this->logger->records[0]['context']['error']);
        self::assertSame(AuditEvent::FAILURE, $this->audit->events[0]->outcome);
        self::assertSame(EmailRetentionStore::BATCH_SIZE, $this->audit->events[0]->details['sent']);
    }

    public function testDueOnlyDuringTheUtcRunHour(): void
    {
        $store = new ScriptedRetentionStore([], []);
        self::assertTrue($this->retention($store, '2026-12-12 01:59:59 UTC')->isDue());
        self::assertTrue($this->retention($store, '2026-12-12 02:30:00 Africa/Lagos')->isDue(), '02:30 WAT is 01:30 UTC');
        self::assertFalse($this->retention($store, '2026-12-12 00:59:59 UTC')->isDue());
        self::assertFalse($this->retention($store, '2026-12-12 02:00:00 UTC')->isDue());
    }

    private function retention(EmailRetentionStore $store, string $now = self::NOW): EmailRetention
    {
        $clock = new FixedClock(new \DateTimeImmutable($now));

        return new EmailRetention($store, new AuditTrail($this->audit, $clock, $this->logger), $clock, $this->logger);
    }
}
