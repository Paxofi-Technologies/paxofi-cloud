<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\HostingDeletionStore;
use PaxofiCloud\Application\Contracts\HostingRemovals;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Contracts\HostingSuspensionStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Hosting\HostingServer;

/**
 * Deletes the ended accounts staff approved (THREAT-MODEL-HOSTING.md HO-86 to
 * HO-91): one at a time, in working hours, after looking at everything again.
 * The server is asked once and then only looked at. The first thing that is
 * not as expected goes to staff and stops the rest of the day.
 *
 * Not readonly: it remembers when it may look again.
 */
final class HostingDeletionRun
{
    public const string BACKUP_MISSING = 'backup_missing';
    public const string ACCOUNT_MISSING = 'account_missing';
    public const string ACCOUNT_DIFFERS = 'account_differs';
    public const string NOT_OURS = 'not_suspended_by_us';
    public const string STILL_THERE = 'still_there';
    public const string UNCONFIRMED = 'unconfirmed';
    public const string REFUSED = 'server_refused';
    public const string UNREACHABLE = 'server_unreachable';

    /** Between two looks, and between two deletions. */
    public const int PAUSE_SECONDS = 60;
    /** A lost answer: the server may still be working on it for this long. */
    public const int SETTLE_SECONDS = 3600;
    public const int BACKUP_READING_SECONDS = 6 * 3600;
    private const string TIMEZONE = 'Africa/Lagos';

    private ?\DateTimeImmutable $notBefore = null;

    /** @param \Closure(string, string): void $alert tells staff: the order that sold the hosting, a fixed code */
    public function __construct(
        private readonly HostingDeletionStore $store,
        private readonly HostingServerStore $servers,
        private readonly HostingRemovals $removals,
        private readonly HostingDeletionGuard $guard,
        private readonly HostingSuspensionStore $facts,
        private readonly EmailOutbox $outbox,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        private readonly \Closure $alert,
        private readonly ?Logger $logger = null,
    ) {
    }

    public function runOnce(): void
    {
        $now = $this->clock->now();
        if ($this->notBefore !== null && $now < $this->notBefore) {
            return;
        }
        $this->notBefore = $now->modify('+' . self::PAUSE_SECONDS . ' seconds');
        // What was sent comes first, at any hour and with the switch off: it only looks.
        $sent = $this->store->sent();
        if ($sent !== null) {
            $this->look($sent, false);

            return;
        }
        $this->readBackups($now);
        $local = $now->setTimezone(new \DateTimeZone(self::TIMEZONE));
        if ((int) $local->format('N') > 5 || (int) $local->format('G') < HostingSuspensionRun::FROM_HOUR || (int) $local->format('G') >= HostingSuspensionRun::UNTIL_HOUR
            || !$this->guard->allows() || $this->store->stoppedSince($local->setTime(0, 0))) {
            return;
        }
        $next = $this->store->next();
        if ($next !== null) {
            $this->delete($next);
        }
    }

    private function delete(HostingDeletion $deletion): void
    {
        $service = $deletion->service;
        // HO-86: held, coming back or being paid since it was approved: the approval no longer counts.
        if (!$this->store->stillDue($deletion->id, $this->clock->now())) {
            return;
        }
        $server = $this->servers->find($service->serverId);
        if ($server === null || $service->simulated !== $this->removals->simulated()) {
            $this->stop($deletion, self::ACCOUNT_DIFFERS);

            return;
        }
        try {
            $found = $this->removals->find($server, $service->userName);
            $backup = $found === null ? null : ($this->removals->backups($server)[$service->userName] ?? null);
        } catch (HostingServerUnreadable $e) {
            $this->stop($deletion, $e->reason === HostingServerUnreadable::REFUSED ? self::REFUSED : self::UNREACHABLE);

            return;
        }
        $problem = match (true) {
            $found === null => self::ACCOUNT_MISSING,
            $found->domain !== $service->domain => self::ACCOUNT_DIFFERS,
            $found->suspendReason === null || !HostingSuspender::isOurs($found->suspendReason) => self::NOT_OURS,
            // The server names a day in its own time zone, so the day after the suspension may still hold older files.
            $backup === null || $deletion->suspendedAt === null || $backup->format('Y-m-d') < $deletion->suspendedAt->modify('+2 days')->format('Y-m-d') => self::BACKUP_MISSING,
            default => null,
        };
        if ($problem !== null) {
            $this->stop($deletion, $problem);

            return;
        }
        // HO-89: the switch and every condition once more, and then written down before the call.
        if (!$this->guard->allows() || !$this->store->send($deletion->id, $backup, $this->clock->now())) {
            return;
        }
        $lost = false;
        try {
            $this->removals->remove($server, $service->userName);
        } catch (HostingServerUnreadable $e) {
            $lost = $e->reason !== HostingServerUnreadable::REFUSED;
        }
        $this->look($deletion, !$lost);
    }

    /** @param bool $answered the server said it was finished, or refused: an account it still has then stays */
    private function look(HostingDeletion $deletion, bool $answered): void
    {
        $now = $this->clock->now();
        $service = $deletion->service;
        $settled = $deletion->sentAt !== null && $now >= $deletion->sentAt->modify('+' . self::SETTLE_SECONDS . ' seconds');
        $server = $this->servers->find($service->serverId);
        try {
            $gone = $server !== null && $this->removals->find($server, $service->userName) === null;
        } catch (HostingServerUnreadable) {
            // Stays as sent, so nothing else is deleted until it is known. The alert goes out at most once a day.
            if ($settled) {
                ($this->alert)($service->orderId, self::UNCONFIRMED);
            }

            return;
        }
        if (!$gone) {
            // After a lost answer the server may still be working on it.
            if ($answered || $settled) {
                $this->stop($deletion, self::STILL_THERE);
            }

            return;
        }
        if ($this->store->deleted($deletion->id, $now, $this->email($deletion))) {
            $this->audit->record(AuditEventType::HOSTING_DELETED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $service->accountId, details: [
                'service' => $service->id, 'server' => $service->serverId, 'approved_by' => $deletion->approvedBy,
            ]);
        }
    }

    private function stop(HostingDeletion $deletion, string $code): void
    {
        if ($this->store->needsStaff($deletion->id, $code, $this->clock->now())) {
            $this->audit->record(AuditEventType::HOSTING_DELETION_STOPPED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $deletion->service->accountId, details: [
                'service' => $deletion->service->id, 'code' => $code, 'approved_by' => $deletion->approvedBy,
            ]);
            ($this->alert)($deletion->service->orderId, $code);
        }
    }

    /** HO-83: the page shows staff the last backup; the check just before the call reads it again. */
    private function readBackups(\DateTimeImmutable $now): void
    {
        foreach ($this->store->backupsToRead($now, $now->modify('-' . self::BACKUP_READING_SECONDS . ' seconds')) as $serverId) {
            $server = $this->servers->find($serverId);
            $this->store->backupsRead($serverId, $server === null ? null : $this->backups($server), $now);
        }
    }

    /** @return array<string, \DateTimeImmutable>|null null when the server gave no answer */
    private function backups(HostingServer $server): ?array
    {
        try {
            return $this->removals->backups($server);
        } catch (HostingServerUnreadable $e) {
            $this->logger?->warning('hosting.backups_unreadable', ['server' => $server->id, 'reason' => $e->reason]);

            return null;
        }
    }

    /** @return (\Closure(): void)|null null when there is nobody to write to */
    private function email(HostingDeletion $deletion): ?\Closure
    {
        $facts = $this->facts->facts($deletion->service->id);
        try {
            $to = $facts === null ? null : new EmailAddress((string) $facts->ownerEmail);
        } catch (\InvalidArgumentException) {
            $to = null;
        }
        if ($facts === null || $to === null) {
            $this->logger?->warning('hosting.state_no_recipient', ['service' => $deletion->service->id, 'stage' => 'deleted']);

            return null;
        }

        return function () use ($to, $facts, $deletion): void {
            $this->outbox->enqueue($to, EmailTemplates::HOSTING_STATE, [
                'name' => $facts->ownerName,
                'stage' => 'deleted',
                'domain' => $facts->domain,
                'plan' => $facts->planName,
                'paid_until' => $facts->paidUntil->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'extra_days' => (string) $facts->extraDays,
                'points_here' => $deletion->pointsHere ? '1' : '0',
            ]);
        };
    }
}
