<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;

/**
 * Runs queued registrant contact changes (THREAT-MODEL-PROVISIONING.md
 * PV-325, PV-328). Reclaims lost leases, then claims due changes one at a
 * time under a lease and calls the domain's registrar outside any
 * transaction. Setting the same contact twice leaves the domain as it was,
 * so an attempt that may have reached the registrar is simply sent again.
 * Simulated domains go only to a simulator, real ones only to a real
 * registrar. Neither the contact nor registrar text is ever logged (PV-327).
 */
final readonly class DomainContactWorker
{
    public const int LEASE_SECONDS = 600;
    public const int MAX_ATTEMPTS = 5;
    /** PV-325: the wait after each failed attempt, as for name servers. */
    public const array WAITS = [1 => 120, 2 => 600, 3 => 3600, 4 => 21600];
    private const int BATCH = 5;

    /** @var array<string, DomainContactChanger> "registrar:simulated" => changer */
    private array $changers;

    /** @param list<DomainContactChanger> $changers */
    public function __construct(
        private DomainContactStore $store,
        private Clock $clock,
        array $changers,
        private AuditTrail $audit,
        private ?ProvisioningStaffAlerts $alerts = null,
        private ?Logger $logger = null,
    ) {
        $byKey = [];
        foreach ($changers as $changer) {
            $byKey[self::key($changer->provider(), $changer->simulated())] = $changer;
        }
        $this->changers = $byKey;
    }

    /** @return int changes run in this pass */
    public function runOnce(): int
    {
        foreach ($this->store->reclaimExpired($this->clock->now(), self::MAX_ATTEMPTS) as $reclaimed) {
            if ($reclaimed->needsStaff) {
                $this->needsStaff($reclaimed->id, $reclaimed->accountId, $reclaimed->orderId, 'worker_lost');
            }
        }
        $ran = 0;
        while ($ran < self::BATCH) {
            $change = $this->store->claim($this->clock->now(), self::LEASE_SECONDS);
            if ($change === null) {
                break;
            }
            $this->run($change);
            $ran++;
        }

        return $ran;
    }

    private function run(ClaimedContactChange $change): void
    {
        // A real domain never reaches the simulator, a simulated one never a real registrar.
        $changer = $this->changers[self::key($change->registrar, $change->simulated)] ?? null;
        try {
            $outcome = $changer === null ? JobOutcome::needsStaff('registrar_unsupported') : $this->send($changer, $change);
        } catch (\Throwable $e) {
            $outcome = JobOutcome::retry('handler_error');
            $this->logger?->error('domain_contacts.change_error', ['change' => $change->id, 'error' => $e::class, 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
        }
        $now = $this->clock->now();
        $wait = self::WAITS[$change->attempt] ?? null;
        [$state, $next] = match ($outcome->result) {
            JobOutcome::SUCCEEDED => [JobState::Succeeded, null],
            // A registry refusal of the contact is the customer's to fix.
            JobOutcome::FAILED => [JobState::Failed, null],
            JobOutcome::RETRY, JobOutcome::DEFERRED => $wait === null || $change->attempt >= self::MAX_ATTEMPTS
                ? [JobState::NeedsStaff, null]
                : [JobState::RetryWait, $now->modify('+' . $wait . ' seconds')],
            default => [JobState::NeedsStaff, null],
        };
        $code = $outcome->code;
        if (!$this->store->finish($change, $state, $code, $next, $now)) {
            return;
        }
        $details = ['change' => $change->id, 'domain' => $change->domainId, 'attempt' => $change->attempt];
        if ($state === JobState::Succeeded) {
            $this->audit->record(AuditEventType::DOMAIN_CONTACT_CHANGE_SUCCEEDED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $change->accountId, details: $details);
        } elseif ($state === JobState::Failed) {
            $this->audit->record(AuditEventType::DOMAIN_CONTACT_CHANGE_FAILED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $change->accountId, details: $details + ['code' => $code ?? 'failed']);
        } elseif ($state === JobState::NeedsStaff) {
            $this->needsStaff($change->id, $change->accountId, $change->orderId, $code ?? 'needs_staff', $change->domainId);
        }
    }

    private function send(DomainContactChanger $changer, ClaimedContactChange $change): JobOutcome
    {
        if ($change->contact === null) {
            return JobOutcome::needsStaff('contact_unreadable');
        }
        $registrant = Registrant::fromContact($change->contact);

        return $registrant === null ? JobOutcome::needsStaff('registrant_invalid') : $changer->changeContacts($change->domain, $registrant);
    }

    private function needsStaff(string $changeId, string $accountId, string $orderId, string $code, ?string $domainId = null): void
    {
        $details = ['change' => $changeId, 'code' => $code];
        if ($domainId !== null) {
            $details['domain'] = $domainId;
        }
        $this->audit->record(AuditEventType::DOMAIN_CONTACT_CHANGE_NEEDS_STAFF, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $accountId, details: $details);
        $this->alerts?->contactChangeNeedsStaff($orderId, $code);
    }

    private static function key(string $registrar, bool $simulated): string
    {
        return $registrar . ':' . ($simulated ? 'simulated' : 'real');
    }
}
