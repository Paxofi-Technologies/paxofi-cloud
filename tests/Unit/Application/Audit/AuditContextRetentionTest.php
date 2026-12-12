<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Audit;

use PaxofiCloud\Application\Audit\AuditContextRetention;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\AuditContextStore;
use PaxofiCloud\Cli\AuditPurgeContextCommand;
use PaxofiCloud\Tests\Support\ConsoleStreams;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedAuditContextStore;
use PHPUnit\Framework\TestCase;

/** Identity threat model T-51, §6.14 (scheduled purge). */
final class AuditContextRetentionTest extends TestCase
{
    private InMemoryAuditLog $audit;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->audit = new InMemoryAuditLog();
        $this->logger = new RecordingLogger();
    }

    public function testCutoffIsExactlyTheFixedPeriodBeforeNow(): void
    {
        $store = new ScriptedAuditContextStore([0]);
        $this->retention($store)->run();

        self::assertSame(180, AuditContextRetention::RETENTION_DAYS);
        self::assertEquals([new \DateTimeImmutable('2026-06-15 01:05:00 UTC')], $store->cutoffs);
    }

    public function testKeepsDeletingFullBatchesThenAuditsCountsOnly(): void
    {
        $full = AuditContextStore::BATCH_SIZE;
        $store = new ScriptedAuditContextStore([$full, $full, 7]);

        $run = $this->retention($store)->run();

        self::assertSame([2 * $full + 7, 3, true, false], [$run->rows, $run->batches, $run->complete, $run->failed]);
        self::assertCount(1, $this->audit->events);
        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::AUDIT_CONTEXT_PURGED, $event->type);
        self::assertSame(AuditEvent::SUCCESS, $event->outcome);
        self::assertSame(['rows' => 2 * $full + 7, 'complete' => true, 'days' => 180], $event->details);
        self::assertSame('audit.context_retention', $this->logger->records[0]['message'] ?? null);
    }

    public function testNothingDeletedMeansNoAuditEventButALogLine(): void
    {
        $this->retention(new ScriptedAuditContextStore([0]))->run();

        self::assertCount(0, $this->audit->events);
        self::assertCount(1, $this->logger->records);
    }

    public function testStopsAtTheBatchCapAndReportsIncomplete(): void
    {
        $store = new ScriptedAuditContextStore(array_fill(0, AuditContextRetention::MAX_BATCHES + 5, AuditContextStore::BATCH_SIZE));

        $run = $this->retention($store)->run();

        self::assertCount(AuditContextRetention::MAX_BATCHES, $store->cutoffs);
        self::assertSame([AuditContextRetention::MAX_BATCHES * AuditContextStore::BATCH_SIZE, false, false], [$run->rows, $run->complete, $run->failed]);
    }

    public function testAFailingBatchIsLoggedAndAuditedAsFailure(): void
    {
        $store = new ScriptedAuditContextStore([AuditContextStore::BATCH_SIZE, AuditContextStore::BATCH_SIZE], failAfter: 1);

        $run = $this->retention($store)->run();

        self::assertSame([AuditContextStore::BATCH_SIZE, false, true], [$run->rows, $run->complete, $run->failed]);
        self::assertSame(AuditEvent::FAILURE, $this->audit->events[0]->outcome ?? null);
        self::assertSame('audit.context_retention_failed', $this->logger->records[0]['message'] ?? null);
        self::assertSame(['error' => \RuntimeException::class, 'rows' => AuditContextStore::BATCH_SIZE], $this->logger->records[0]['context'] ?? null);
    }

    public function testIsDueOnlyInTheRunHour(): void
    {
        $store = new ScriptedAuditContextStore();
        self::assertTrue($this->retention($store, '2026-12-12 01:59:59 UTC')->isDue());
        self::assertTrue($this->retention($store, '2026-12-12 02:30:00 +01:00')->isDue());
        self::assertFalse($this->retention($store, '2026-12-12 02:00:00 UTC')->isDue());
        self::assertFalse($this->retention($store, '2026-12-12 00:59:59 UTC')->isDue());
    }

    public function testTheCommandTakesNoArgumentsAndPrintsCounts(): void
    {
        $streams = new ConsoleStreams();
        $command = new AuditPurgeContextCommand(fn (): AuditContextRetention => $this->retention(new ScriptedAuditContextStore([3])), $streams->console());

        self::assertSame(1, $command->execute(['--days=0']));
        self::assertStringContainsString('fixed at 180 days', $streams->errors());
        self::assertSame(0, $command->execute([]));
        self::assertSame("audit context purged rows=3 complete=yes\n", $streams->output());

        $streams = new ConsoleStreams();
        $failing = new AuditPurgeContextCommand(fn (): AuditContextRetention => $this->retention(new ScriptedAuditContextStore([], failAfter: 0)), $streams->console());
        self::assertSame(1, $failing->execute([]));
        self::assertSame("audit context purged rows=0 complete=no\n", $streams->output());
    }

    private function retention(ScriptedAuditContextStore $store, string $now = '2026-12-12 01:05:00 UTC'): AuditContextRetention
    {
        $clock = new FixedClock(new \DateTimeImmutable($now));

        return new AuditContextRetention($store, new AuditTrail($this->audit, $clock, $this->logger), $clock, $this->logger);
    }
}
