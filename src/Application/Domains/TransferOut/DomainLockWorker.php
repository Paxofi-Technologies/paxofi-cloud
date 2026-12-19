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
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;

/**
 * Runs queued lock, unlock and transfer code requests in the provider worker
 * (THREAT-MODEL-PROVISIONING.md PV-277, PV-278, PV-286). Reclaims lost
 * leases, then claims due requests one at a time under a lease and calls the
 * domain's registrar outside any transaction. Every call is safe to repeat.
 * The transfer code is held only in memory until it is put in the owner's
 * email, which the outbox seals to the mail worker's key (PV-278).
 */
final readonly class DomainLockWorker
{
    public const int LEASE_SECONDS = 600;
    public const int MAX_ATTEMPTS = 5;
    /** PV-277: the wait after each failed attempt. */
    public const array WAITS = [1 => 120, 2 => 600, 3 => 3600, 4 => 21600];
    private const int BATCH = 5;

    /** @var array<string, DomainLocker> "registrar:simulated|real" => locker */
    private array $lockers;

    /** @param list<DomainLocker> $lockers */
    public function __construct(
        private DomainLockStore $store,
        private Clock $clock,
        array $lockers,
        private EmailOutbox $outbox,
        private AuditTrail $audit,
        private ?ProvisioningStaffAlerts $alerts = null,
        private ?Logger $logger = null,
    ) {
        $byKey = [];
        foreach ($lockers as $locker) {
            $byKey[DomainTransferOut::key($locker->provider(), $locker->simulated())] = $locker;
        }
        $this->lockers = $byKey;
    }

    /** @return int requests run in this pass */
    public function runOnce(): int
    {
        foreach ($this->store->reclaimExpired($this->clock->now(), self::MAX_ATTEMPTS) as $reclaimed) {
            if ($reclaimed->needsStaff) {
                $this->needsStaff($reclaimed->id, $reclaimed->accountId, $reclaimed->orderId, 'worker_lost');
            }
        }
        $ran = 0;
        while ($ran < self::BATCH) {
            $request = $this->store->claim($this->clock->now(), self::LEASE_SECONDS);
            if ($request === null) {
                break;
            }
            $this->run($request);
            $ran++;
        }

        return $ran;
    }

    private function run(ClaimedLockRequest $request): void
    {
        // PV-171: a real domain never reaches the simulator, a simulated one never a real registrar.
        $locker = $this->lockers[DomainTransferOut::key($request->registrar, $request->simulated)] ?? null;
        try {
            if ($locker === null) {
                $outcome = JobOutcome::needsStaff('registrar_unsupported');
            } elseif ($request->kind === LockRequest::AUTH_CODE) {
                $outcome = $this->sendCode($locker, $request);
            } else {
                $outcome = $locker->setLock($request->domain, $request->kind === LockRequest::LOCK);
            }
        } catch (\Throwable $e) {
            $outcome = JobOutcome::retry('handler_error');
            $this->logger?->error('domain_lock.request_error', ['request' => $request->id, 'error' => $e::class, 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
        }
        $now = $this->clock->now();
        $wait = self::WAITS[$request->attempt] ?? null;
        [$state, $next] = match ($outcome->result) {
            JobOutcome::SUCCEEDED => [JobState::Succeeded, null],
            JobOutcome::FAILED => [JobState::Failed, null],
            JobOutcome::RETRY, JobOutcome::DEFERRED => $wait === null || $request->attempt >= self::MAX_ATTEMPTS
                ? [JobState::NeedsStaff, null]
                : [JobState::RetryWait, $now->modify('+' . $wait . ' seconds')],
            default => [JobState::NeedsStaff, null],
        };
        $code = $outcome->code;
        if (!$this->store->finish($request, $state, $code, $next, $now)) {
            return;
        }
        $details = ['request' => $request->id, 'domain' => $request->domainId, 'kind' => $request->kind, 'attempt' => $request->attempt];
        if ($state === JobState::Succeeded) {
            $this->audit->record(AuditEventType::DOMAIN_LOCK_REQUEST_SUCCEEDED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $request->accountId, details: $details);
        } elseif ($state === JobState::Failed) {
            $this->audit->record(AuditEventType::DOMAIN_LOCK_REQUEST_FAILED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $request->accountId, details: $details + ['code' => $code ?? 'failed']);
        } elseif ($state === JobState::NeedsStaff) {
            $this->needsStaff($request->id, $request->accountId, $request->orderId, $code ?? 'needs_staff', $request->domainId);
        }
    }

    /** PV-278: read the code and put it straight into the owner's email; it is never returned, logged or stored here. */
    private function sendCode(DomainLocker $locker, ClaimedLockRequest $request): JobOutcome
    {
        if ($request->ownerEmail === null || $request->ownerName === null) {
            return JobOutcome::needsStaff('owner_email_missing');
        }
        $read = $locker->authCode($request->domain);
        $code = $read->value();
        if ($code === null) {
            return $read->problem ?? JobOutcome::needsStaff('auth_code_unreadable');
        }
        $this->outbox->enqueue(new EmailAddress($request->ownerEmail), EmailTemplates::DOMAIN_TRANSFER_CODE, [
            'name' => $request->ownerName,
            'domain' => $request->domain,
            'code' => $code,
        ]);

        return JobOutcome::succeeded();
    }

    private function needsStaff(string $requestId, string $accountId, string $orderId, string $code, ?string $domainId = null): void
    {
        $details = ['request' => $requestId, 'code' => $code];
        if ($domainId !== null) {
            $details['domain'] = $domainId;
        }
        $this->audit->record(AuditEventType::DOMAIN_LOCK_REQUEST_NEEDS_STAFF, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $accountId, details: $details);
        $this->alerts?->lockRequestNeedsStaff($orderId, $code);
    }
}
