<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;

/**
 * The provider worker's lock sweep (THREAT-MODEL-PROVISIONING.md PV-280,
 * PV-281): locks domains that have never been locked, reads the transfer
 * status of unlocked domains at most every 6 hours, records a transfer out
 * that started or finished and tells the owner, and re-locks a domain
 * unlocked for 7 days unless a transfer out is pending. Runs at most every
 * 15 minutes per worker and never holds up jobs: a failure is logged by
 * class only and tried again next time.
 */
final class TransferOutWatch
{
    public const int CHECK_SECONDS = 21600;
    private const int INTERVAL_SECONDS = 900;
    private const int BATCH = 20;
    private ?\DateTimeImmutable $lastRun = null;

    /** @var array<string, DomainLocker> */
    private readonly array $lockers;

    /** @param list<DomainLocker> $lockers */
    public function __construct(
        private readonly DomainLockStore $store,
        private readonly Clock $clock,
        array $lockers,
        private readonly EmailOutbox $outbox,
        private readonly AuditTrail $audit,
        private readonly ?Logger $logger = null,
    ) {
        $byKey = [];
        foreach ($lockers as $locker) {
            $byKey[DomainTransferOut::key($locker->provider(), $locker->simulated())] = $locker;
        }
        $this->lockers = $byKey;
    }

    /** @return int locks queued and statuses read */
    public function runOnce(): int
    {
        $now = $this->clock->now();
        if ($this->lockers === [] || ($this->lastRun !== null && $now < $this->lastRun->modify('+' . self::INTERVAL_SECONDS . ' seconds'))) {
            return 0;
        }
        $this->lastRun = $now;
        try {
            return $this->lockNew($now) + $this->watchUnlocked($now);
        } catch (\Throwable $e) {
            $this->logger?->error('domains.transfer_out_watch_failed', ['exception' => $e::class]);

            return 0;
        }
    }

    /** PV-280, DM-5: newly registered and transferred-in domains are locked. */
    private function lockNew(\DateTimeImmutable $now): int
    {
        $queued = 0;
        foreach ($this->store->neverLocked(array_keys($this->lockers), self::BATCH) as $domain) {
            if (isset($this->lockers[$domain->key()]) && $this->store->queueLock($domain->domainId, $domain->accountId, $now)) {
                $queued++;
            }
        }

        return $queued;
    }

    /** PV-281: no webhooks (DM-24), so unlocked domains are read on a schedule. */
    private function watchUnlocked(\DateTimeImmutable $now): int
    {
        $read = 0;
        foreach ($this->store->unlockedDue($now->modify('-' . self::CHECK_SECONDS . ' seconds'), self::BATCH) as $domain) {
            $locker = $this->lockers[$domain->key()] ?? null;
            if ($locker === null) {
                continue;
            }
            $status = $locker->transferOutStatus($domain->name);
            $read++;
            $changed = $this->store->checked($domain->domainId, $domain->accountId, $status->state, $now);
            if ($status->state === TransferOutStatus::PENDING && $changed) {
                $this->announce($domain, AuditEventType::DOMAIN_TRANSFER_OUT_STARTED, 'started');
            } elseif ($status->state === TransferOutStatus::GONE && $changed) {
                $this->announce($domain, AuditEventType::DOMAIN_TRANSFER_OUT_COMPLETED, 'left');
            } elseif ($status->state === TransferOutStatus::NONE && $domain->unlockedAt !== null
                && $now >= $domain->unlockedAt->modify('+' . DomainTransferOut::RELOCK_DAYS . ' days')) {
                // PV-280, D-2: locked again after 7 days when no transfer out is under way.
                $this->store->queueLock($domain->domainId, $domain->accountId, $now);
            }
        }

        return $read;
    }

    private function announce(WatchedDomain $domain, string $event, string $outcome): void
    {
        $this->audit->record($event, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $domain->accountId, details: ['domain' => $domain->domainId]);
        if ($domain->ownerEmail === null || $domain->ownerName === null) {
            return;
        }
        try {
            $this->outbox->enqueue(new EmailAddress($domain->ownerEmail), EmailTemplates::DOMAIN_TRANSFER_OUT, [
                'name' => $domain->ownerName,
                'domain' => $domain->name,
                'outcome' => $outcome,
            ]);
        } catch (\Throwable $e) {
            $this->logger?->error('domains.transfer_out_notice_failed', ['exception' => $e::class]);
        }
    }
}
