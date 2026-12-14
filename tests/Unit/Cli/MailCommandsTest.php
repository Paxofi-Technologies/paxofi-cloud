<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Cli;

use PaxofiCloud\Application\Audit\AuditContextRetention;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Email\DeliveryAlerts;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailRetention;
use PaxofiCloud\Application\Email\RetentionBatch;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Cli\MailKeygenCommand;
use PaxofiCloud\Cli\MailPurgeCommand;
use PaxofiCloud\Cli\MailWorkCommand;
use PaxofiCloud\Infrastructure\Email\EmailWorker;
use PaxofiCloud\Infrastructure\Email\OutboxSealer;
use PaxofiCloud\Infrastructure\Email\RecipientPolicy;
use PaxofiCloud\Tests\Support\ConsoleStreams;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryOutbox;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedAuditContextStore;
use PaxofiCloud\Tests\Support\ScriptedEmailSender;
use PaxofiCloud\Tests\Support\ScriptedRetentionStore;
use PHPUnit\Framework\TestCase;

final class MailCommandsTest extends TestCase
{
    public function testKeygenPrintsAMatchingKeyPair(): void
    {
        $streams = new ConsoleStreams();
        self::assertSame(0, (new MailKeygenCommand($streams->console()))->execute([]));

        self::assertSame(1, preg_match('/^EMAIL_OUTBOX_PUBLIC_KEY=(\S+)\nEMAIL_OUTBOX_SECRET_KEY=(\S+)\n$/', $streams->output(), $m));
        \assert(isset($m[1], $m[2]));
        $sealer = OutboxSealer::forOpening($m[1], $m[2]);
        self::assertSame('hello', $sealer->open($sealer->seal('hello')));
    }

    public function testWorkOnceProcessesTheQueueAndExits(): void
    {
        $pair = OutboxSealer::generateKeyPair();
        $clock = new MutableClock(new \DateTimeImmutable('2026-10-26 09:00 UTC'));
        $outbox = new InMemoryOutbox(OutboxSealer::forSealing($pair['public']), $clock);
        $outbox->enqueue(new EmailAddress('ada@paxofi.com'), 'account-exists', []);
        $sender = new ScriptedEmailSender();
        $worker = new EmailWorker($outbox, OutboxSealer::forOpening($pair['public'], $pair['secret']), new EmailTemplates('https://cloud-staging.paxofi.com'), $sender, RecipientPolicy::fromEnvironment('production', ''), $clock, new RecordingLogger());
        $streams = new ConsoleStreams();

        self::assertSame(0, (new MailWorkCommand(static fn (): EmailWorker => $worker, $streams->console()))->execute(['--once']));
        self::assertSame(1, $sender->calls);
        self::assertStringContainsString('Processed 1 email(s).', $streams->output());
    }

    public function testMissingConfigurationFailsWithoutLeakingSecrets(): void
    {
        $streams = new ConsoleStreams();
        $command = new MailWorkCommand(static fn (): EmailWorker => throw new \InvalidArgumentException('EMAIL_OUTBOX_SECRET_KEY must be set for the mail worker.'), $streams->console());

        self::assertSame(1, $command->execute(['--once']));
        self::assertStringContainsString('Mail worker is not configured', $streams->errors());
    }

    public function testPurgePrintsCountsOnly(): void
    {
        $store = new ScriptedRetentionStore([new RetentionBatch(4, 6)], [new RetentionBatch(1, 0)]);
        $streams = new ConsoleStreams();

        self::assertSame(0, (new MailPurgeCommand(fn (): EmailRetention => $this->retention($store, '2026-12-12 15:00 UTC'), $streams->console()))->execute([]));
        self::assertSame("email retention sent=4 dead=1 events=6 complete=yes\n", $streams->output());
    }

    public function testPurgeTakesNoArgumentsSoThePeriodCannotBeChanged(): void
    {
        $store = new ScriptedRetentionStore([], []);
        $streams = new ConsoleStreams();

        self::assertSame(1, (new MailPurgeCommand(fn (): EmailRetention => $this->retention($store, '2026-12-12 15:00 UTC'), $streams->console()))->execute(['--days=0']));
        self::assertSame([], $store->sentCutoffs);
        self::assertStringContainsString('fixed at 90 days', $streams->errors());
    }

    public function testWorkerRunsRetentionOnceInTheRunHourAndKeepsSending(): void
    {
        [$command, $sender, $store] = $this->workerWithRetention('2026-12-12 01:10 UTC');

        self::assertSame(0, $command->execute(['--max-seconds=1']));
        self::assertSame(1, $sender->calls);
        self::assertCount(1, $store->sentCutoffs, 'once per process, however many loops');
    }

    public function testWorkerSkipsRetentionOutsideTheRunHourAndWithOnce(): void
    {
        [$command, , $store] = $this->workerWithRetention('2026-12-12 09:00 UTC');
        self::assertSame(0, $command->execute(['--max-seconds=1']));
        self::assertSame([], $store->sentCutoffs);

        [$command, , $store] = $this->workerWithRetention('2026-12-12 01:10 UTC');
        self::assertSame(0, $command->execute(['--once']));
        self::assertSame([], $store->sentCutoffs);
    }

    public function testRetentionFailureDoesNotStopSending(): void
    {
        $pair = OutboxSealer::generateKeyPair();
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-12 01:10 UTC'));
        $outbox = new InMemoryOutbox(OutboxSealer::forSealing($pair['public']), $clock);
        $outbox->enqueue(new EmailAddress('ada@paxofi.com'), 'account-exists', []);
        $sender = new ScriptedEmailSender();
        $worker = new EmailWorker($outbox, OutboxSealer::forOpening($pair['public'], $pair['secret']), new EmailTemplates('https://cloud-staging.paxofi.com'), $sender, RecipientPolicy::fromEnvironment('production', ''), $clock, new RecordingLogger());
        $streams = new ConsoleStreams();
        $builds = 0;
        $command = new MailWorkCommand(static fn (): EmailWorker => $worker, $streams->console(), static function (int $seconds): void {
        }, static function () use (&$builds): EmailRetention {
            $builds++;

            throw new \RuntimeException('database gone');
        });

        self::assertSame(0, $command->execute(['--max-seconds=1']));
        self::assertSame(1, $sender->calls);
        self::assertSame(1, $builds, 'not retried in a tight loop');
        self::assertStringContainsString('Email retention failed: RuntimeException', $streams->errors());
    }

    public function testWorkerPurgesAuditContextOnceInTheRunHourAndKeepsSending(): void
    {
        foreach (['2026-12-12 01:10 UTC' => 1, '2026-12-12 09:00 UTC' => 0] as $now => $expected) {
            [$worker, $sender] = $this->plainWorker();
            $store = new ScriptedAuditContextStore([AuditContextRetention::MAX_BATCHES]);
            $command = new MailWorkCommand(static fn (): EmailWorker => $worker, (new ConsoleStreams())->console(), static function (int $seconds): void {
            }, auditContext: fn (): AuditContextRetention => $this->auditContext($store, $now));

            self::assertSame(0, $command->execute(['--max-seconds=1']));
            self::assertSame(1, $sender->calls);
            self::assertCount($expected, $store->cutoffs, 'once per process in the run hour (T-51), never outside it');
        }

        [$worker] = $this->plainWorker();
        $store = new ScriptedAuditContextStore();
        $command = new MailWorkCommand(static fn (): EmailWorker => $worker, (new ConsoleStreams())->console(), auditContext: fn (): AuditContextRetention => $this->auditContext($store, '2026-12-12 01:10 UTC'));
        self::assertSame(0, $command->execute(['--once']));
        self::assertSame([], $store->cutoffs);
    }

    public function testAuditContextPurgeFailureDoesNotStopSending(): void
    {
        [$worker, $sender] = $this->plainWorker();
        $streams = new ConsoleStreams();
        $builds = 0;
        $command = new MailWorkCommand(static fn (): EmailWorker => $worker, $streams->console(), static function (int $seconds): void {
        }, auditContext: static function () use (&$builds): AuditContextRetention {
            $builds++;

            throw new \RuntimeException('database gone');
        });

        self::assertSame(0, $command->execute(['--max-seconds=1']));
        self::assertSame(1, $sender->calls);
        self::assertSame(1, $builds, 'not retried in a tight loop');
        self::assertStringContainsString('Audit context purge failed: RuntimeException', $streams->errors());

        [$worker, $sender] = $this->plainWorker();
        $streams = new ConsoleStreams();
        $command = new MailWorkCommand(static fn (): EmailWorker => $worker, $streams->console(), static function (int $seconds): void {
        }, auditContext: fn (): AuditContextRetention => $this->auditContext(new ScriptedAuditContextStore([], failAfter: 0), '2026-12-12 01:10 UTC'));
        self::assertSame(0, $command->execute(['--max-seconds=1']));
        self::assertSame(1, $sender->calls);
        self::assertStringContainsString('Audit context purge stopped early', $streams->errors());
    }

    public function testWorkerChecksDeliveryAlertsInTheLoopButNotWithOnce(): void
    {
        [$worker] = $this->plainWorker();
        $builds = 0;
        $alerts = static function () use (&$builds): DeliveryAlerts {
            $builds++;

            throw new \RuntimeException('redis gone');
        };
        $streams = new ConsoleStreams();
        $command = new MailWorkCommand(static fn (): EmailWorker => $worker, $streams->console(), static function (int $seconds): void {
        }, alerts: $alerts);

        self::assertSame(0, $command->execute(['--max-seconds=1']));
        self::assertSame(2, $builds, 'rates and quota checked once each, then not again for 15 minutes and an hour');
        self::assertStringContainsString('Email delivery alerts failed: RuntimeException', $streams->errors());
        self::assertStringContainsString('Email quota check failed: RuntimeException', $streams->errors());

        $builds = 0;
        [$worker] = $this->plainWorker();
        $command = new MailWorkCommand(static fn (): EmailWorker => $worker, (new ConsoleStreams())->console(), alerts: $alerts);
        self::assertSame(0, $command->execute(['--once']));
        self::assertSame(0, $builds);
    }

    /** @return array{EmailWorker, ScriptedEmailSender} */
    private function plainWorker(): array
    {
        $pair = OutboxSealer::generateKeyPair();
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-12 09:00 UTC'));
        $outbox = new InMemoryOutbox(OutboxSealer::forSealing($pair['public']), $clock);
        $outbox->enqueue(new EmailAddress('ada@paxofi.com'), 'account-exists', []);
        $sender = new ScriptedEmailSender();

        return [new EmailWorker($outbox, OutboxSealer::forOpening($pair['public'], $pair['secret']), new EmailTemplates('https://cloud-staging.paxofi.com'), $sender, RecipientPolicy::fromEnvironment('production', ''), $clock, new RecordingLogger()), $sender];
    }

    /** @return array{MailWorkCommand, ScriptedEmailSender, ScriptedRetentionStore} */
    private function workerWithRetention(string $now): array
    {
        $pair = OutboxSealer::generateKeyPair();
        $clock = new MutableClock(new \DateTimeImmutable($now));
        $outbox = new InMemoryOutbox(OutboxSealer::forSealing($pair['public']), $clock);
        $outbox->enqueue(new EmailAddress('ada@paxofi.com'), 'account-exists', []);
        $sender = new ScriptedEmailSender();
        $worker = new EmailWorker($outbox, OutboxSealer::forOpening($pair['public'], $pair['secret']), new EmailTemplates('https://cloud-staging.paxofi.com'), $sender, RecipientPolicy::fromEnvironment('production', ''), $clock, new RecordingLogger());
        $store = new ScriptedRetentionStore([], []);
        $retention = $this->retention($store, $now);
        $command = new MailWorkCommand(static fn (): EmailWorker => $worker, (new ConsoleStreams())->console(), static function (int $seconds): void {
        }, static fn (): EmailRetention => $retention);

        return [$command, $sender, $store];
    }

    private function auditContext(ScriptedAuditContextStore $store, string $now): AuditContextRetention
    {
        $clock = new MutableClock(new \DateTimeImmutable($now));
        $logger = new RecordingLogger();

        return new AuditContextRetention($store, new AuditTrail(new InMemoryAuditLog(), $clock, $logger), $clock, $logger);
    }

    private function retention(ScriptedRetentionStore $store, string $now): EmailRetention
    {
        $clock = new MutableClock(new \DateTimeImmutable($now));
        $logger = new RecordingLogger();

        return new EmailRetention($store, new AuditTrail(new InMemoryAuditLog(), $clock, $logger), $clock, $logger);
    }
}
