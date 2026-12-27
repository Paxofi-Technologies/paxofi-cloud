<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

use PaxofiCloud\Application\Domains\Verification\RegistrantVerificationReminders;
use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Domains\Dns\DnsChangeWorker;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenewWorker;
use PaxofiCloud\Application\Domains\Expiry\DomainExpiryReminders;
use PaxofiCloud\Application\Domains\Contacts\DomainContactWorker;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerWorker;
use PaxofiCloud\Application\Domains\TransferOut\DomainLockWorker;
use PaxofiCloud\Application\Domains\Sync\DomainSync;
use PaxofiCloud\Application\Domains\Dns\Cleanup\DnsZoneCleanup;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutWatch;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyWorker;
use PaxofiCloud\Application\Contracts\ProvisioningJobStore;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferCodePurge;
use PaxofiCloud\Domain\Provisioning\Backoff;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;

/**
 * Runs provisioning jobs (THREAT-MODEL-PROVISIONING.md PV-5 to PV-11). Each
 * pass first reclaims jobs whose worker died, then claims due jobs one at a
 * time under a lease, runs the kind's handler outside any transaction and
 * records the classified outcome. Only kinds with a handler are claimed
 * (PV-10). An uncertain job is never marked failed: money may have been
 * spent, so a person decides (PV-7, PV-T8). Each pass also runs due WHOIS
 * privacy changes of registered domains (PV-118).
 */
final readonly class ProvisioningWorker
{
    public const int LEASE_SECONDS = 600;
    private const int BATCH = 5;

    /** @var array<string, ProvisioningHandler> kind => handler */
    private array $handlers;

    /**
     * @param list<ProvisioningHandler> $handlers
     * @param \Closure(int, int): int|null $random jitter source, for tests
     * @param ProvisioningStaffAlerts|null $alerts told of every job that needs staff, and asked for the daily summary (PV-41, PV-45)
     * @param Logger|null $logger told of every handler exception, by class, code and place only (PV-8)
     * @param DomainPrivacyWorker|null $privacy WHOIS privacy changes after registration (PV-118)
     * @param DomainNameServerWorker|null $nameServers name server changes (PV-170)
     * @param DomainExpiryReminders|null $reminders expiry reminder emails, at most every 15 minutes (PV-224)
     * @param DnsChangeWorker|null $dns DNS record changes (domain management DM-1)
     * @param DomainAutoRenewWorker|null $autoRenew auto-renew from account credit, at most every hour (PV-237)
     * @param TransferCodePurge|null $transferCodes purges transfer codes that will never be sent, at most every 15 minutes (PV-262)
     * @param DomainLockWorker|null $locks lock, unlock and transfer code requests (PV-277)
     * @param TransferOutWatch|null $transferOut locks new domains, watches unlocked ones, at most every 15 minutes (PV-280, PV-281)
     * @param DomainSync|null $sync reads each domain at its registrar once a day, at most every 15 minutes (PV-302, PV-303)
     * @param DomainContactWorker|null $contacts registrant contact changes (PV-325)
     * @param DnsZoneCleanup|null $zoneCleanup removes the zones of domains that have left us and flags records naming unused PaxofiCloud hosts (PV-348 to PV-352)
     * @param RegistrantVerificationReminders|null $verification day 1 and day 7 reminders to confirm the registrant email, at most every 15 minutes (PV-330)
     * @param ProvisioningCustomerNotices|null $customers emails the owner once a domain is registered or hosting is ready (E-19)
     */
    public function __construct(
        private ProvisioningJobStore $jobs,
        private Clock $clock,
        array $handlers,
        private ?\Closure $random = null,
        private ?ProvisioningStaffAlerts $alerts = null,
        private ?Logger $logger = null,
        private ?DomainPrivacyWorker $privacy = null,
        private ?DomainNameServerWorker $nameServers = null,
        private ?DomainExpiryReminders $reminders = null,
        private ?DnsChangeWorker $dns = null,
        private ?DomainAutoRenewWorker $autoRenew = null,
        private ?TransferCodePurge $transferCodes = null,
        private ?DomainLockWorker $locks = null,
        private ?TransferOutWatch $transferOut = null,
        private ?DomainSync $sync = null,
        private ?RegistrantVerificationReminders $verification = null,
        private ?DomainContactWorker $contacts = null,
        private ?DnsZoneCleanup $zoneCleanup = null,
        private ?ProvisioningCustomerNotices $customers = null,
    ) {
        $byKind = [];
        foreach ($handlers as $handler) {
            $byKind[$handler->kind()->value] = $handler;
        }
        $this->handlers = $byKind;
    }

    /** @return int jobs and privacy changes run in this pass */
    public function runOnce(): int
    {
        foreach ($this->jobs->reclaimExpired($this->clock->now()) as $reclaimed) {
            // PV-7 then PV-41: a lost lease on the last attempt also needs a person.
            if ($reclaimed->needsStaff) {
                $this->alerts?->jobNeedsStaff($reclaimed->orderId, $reclaimed->kind, 'worker_lost', true);
            }
        }
        $this->alerts?->dailySummary();
        $ran = ($this->privacy?->runOnce() ?? 0) + ($this->nameServers?->runOnce() ?? 0) + ($this->dns?->runOnce() ?? 0) + ($this->locks?->runOnce() ?? 0) + ($this->contacts?->runOnce() ?? 0);
        $this->remind();
        $this->autoRenew();
        // PV-262: never throws and is not counted as work.
        $this->transferCodes?->runOnce();
        // PV-280, PV-281: never throws and is not counted as work.
        $this->transferOut?->runOnce();
        // PV-303: never throws and is not counted as work.
        $this->sync?->runOnce();
        // PV-348 to PV-352: never throws and is not counted as work.
        $this->zoneCleanup?->runOnce();
        if ($this->handlers === []) {
            return $ran;
        }
        $kinds = array_map(static fn (string $kind): JobKind => JobKind::from($kind), array_keys($this->handlers));
        $jobs = 0;
        while ($jobs < self::BATCH) {
            $job = $this->jobs->claim($kinds, $this->clock->now(), self::LEASE_SECONDS);
            if ($job === null) {
                break;
            }
            $this->run($job);
            $jobs++;
        }

        return $ran + $jobs;
    }

    /** PV-224: reminders never hold up jobs; a failure is logged by class only and tried again next interval. They are not counted as work, so the idle sleep is unchanged. */
    private function remind(): void
    {
        try {
            $this->reminders?->runOnce();
        } catch (\Throwable $e) {
            $this->logger?->error('domains.expiry_reminders_failed', ['exception' => $e::class]);
        }
        // PV-330: the same rules as expiry reminders.
        try {
            $this->verification?->runOnce();
        } catch (\Throwable $e) {
            $this->logger?->error('domains.verification_reminders_failed', ['exception' => $e::class]);
        }
    }

    /** PV-237: like reminders, the run never holds up jobs; a failure is logged by class only. The renewal orders it pays are claimed below in a later pass. */
    private function autoRenew(): void
    {
        try {
            $this->autoRenew?->runOnce();
        } catch (\Throwable $e) {
            $this->logger?->error('domains.auto_renew_run_failed', ['exception' => $e::class]);
        }
    }

    private function run(ClaimedJob $job): void
    {
        $uncertain = $job->uncertain;
        $handler = $this->handlers[$job->kind->value] ?? null;
        try {
            // Only kinds with a handler are claimed (PV-10); a missing one never reached a provider.
            $outcome = $handler === null ? JobOutcome::retry('no_handler') : $handler->run($job);
            // PV-266: a waiting outcome means the provider confirmed the work is under way, so nothing is uncertain any more.
            $uncertain = $outcome->result === JobOutcome::WAITING ? false : ($uncertain || $outcome->uncertain);
        } catch (\Throwable $e) {
            // The call may have reached the provider before failing (PV-8).
            $outcome = JobOutcome::retry('handler_error');
            $uncertain = true;
            $this->logHandlerError($job, $e);
        }
        $now = $this->clock->now();
        [$state, $next] = match ($outcome->result) {
            JobOutcome::SUCCEEDED => [JobState::Succeeded, null],
            JobOutcome::NEEDS_STAFF => [JobState::NeedsStaff, null],
            JobOutcome::FAILED => [$uncertain ? JobState::NeedsStaff : JobState::Failed, null],
            // PV-52: nothing was sent; due again later, and the attempt is given back.
            JobOutcome::DEFERRED => [JobState::RetryWait, $now->modify('+' . ($outcome->deferSeconds ?? 60) . ' seconds')],
            // PV-266: under way at the provider; due again later, and the attempt is given back.
            JobOutcome::WAITING => [JobState::RetryWait, $now->modify('+' . ($outcome->deferSeconds ?? JobOutcome::MAX_WAIT_SECONDS) . ' seconds')],
            default => $this->retry($job->attempt, $uncertain, $now),
        };
        $deferred = $outcome->result === JobOutcome::DEFERRED || $outcome->result === JobOutcome::WAITING;
        $written = $this->jobs->finish($job, $state, $outcome->code, $outcome->providerRef, $uncertain, $next, $now, attemptUsed: !$deferred);
        // PV-41: only once the write has committed; a worker that lost its lease wrote nothing and says nothing.
        if ($written && $state === JobState::NeedsStaff) {
            $this->alerts?->jobNeedsStaff($job->orderId, $job->kind, $outcome->code ?? 'needs_staff', $uncertain);
        }
        // E-19: likewise; it never throws.
        if ($written && $state === JobState::Succeeded) {
            $this->customers?->succeeded($job);
        }
    }

    /** @return array{0: JobState, 1: ?\DateTimeImmutable} */
    private function retry(int $attempt, bool $uncertain, \DateTimeImmutable $now): array
    {
        $wait = Backoff::after($attempt, $this->random);
        if ($wait === null) {
            return [$uncertain ? JobState::NeedsStaff : JobState::Failed, null];
        }

        return [JobState::RetryWait, $now->modify('+' . $wait . ' seconds')];
    }

    /**
     * PV-8, PV-T43: enough to find the cause (class, code, where it was thrown), never the message, which may hold
     * provider or customer data. For a database error, the SQLSTATE and the driver's error number.
     */
    private function logHandlerError(ClaimedJob $job, \Throwable $e): void
    {
        $context = [
            'job' => $job->id,
            'kind' => $job->kind->value,
            'attempt' => $job->attempt,
            'error' => $e::class,
            'code' => (string) $e->getCode(),
            'at' => basename($e->getFile()) . ':' . $e->getLine(),
        ];
        $previous = $e->getPrevious();
        if ($previous !== null) {
            $context['cause'] = $previous::class;
        }
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException) {
                $context['sqlstate'] = is_string($cause->errorInfo[0] ?? null) ? $cause->errorInfo[0] : 'unknown';
                $context['driver_code'] = is_int($cause->errorInfo[1] ?? null) ? $cause->errorInfo[1] : 0;
                break;
            }
        }
        $this->logger?->error('provisioning.handler_error', $context);
    }
}
