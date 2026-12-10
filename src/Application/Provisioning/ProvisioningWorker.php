<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ProvisioningJobStore;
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
 * spent, so a person decides (PV-7, PV-T8).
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
     */
    public function __construct(
        private ProvisioningJobStore $jobs,
        private Clock $clock,
        array $handlers,
        private ?\Closure $random = null,
    ) {
        $byKind = [];
        foreach ($handlers as $handler) {
            $byKind[$handler->kind()->value] = $handler;
        }
        $this->handlers = $byKind;
    }

    /** @return int jobs run in this pass */
    public function runOnce(): int
    {
        $this->jobs->reclaimExpired($this->clock->now());
        if ($this->handlers === []) {
            return 0;
        }
        $kinds = array_map(static fn (string $kind): JobKind => JobKind::from($kind), array_keys($this->handlers));
        $ran = 0;
        while ($ran < self::BATCH) {
            $job = $this->jobs->claim($kinds, $this->clock->now(), self::LEASE_SECONDS);
            if ($job === null) {
                break;
            }
            $this->run($job);
            $ran++;
        }

        return $ran;
    }

    private function run(ClaimedJob $job): void
    {
        $uncertain = $job->uncertain;
        $handler = $this->handlers[$job->kind->value] ?? null;
        try {
            // Only kinds with a handler are claimed (PV-10); a missing one never reached a provider.
            $outcome = $handler === null ? JobOutcome::retry('no_handler') : $handler->run($job);
            $uncertain = $uncertain || $outcome->uncertain;
        } catch (\Throwable) {
            // The call may have reached the provider before failing (PV-8).
            $outcome = JobOutcome::retry('handler_error');
            $uncertain = true;
        }
        $now = $this->clock->now();
        [$state, $next] = match ($outcome->result) {
            JobOutcome::SUCCEEDED => [JobState::Succeeded, null],
            JobOutcome::NEEDS_STAFF => [JobState::NeedsStaff, null],
            JobOutcome::FAILED => [$uncertain ? JobState::NeedsStaff : JobState::Failed, null],
            default => $this->retry($job->attempt, $uncertain, $now),
        };
        $this->jobs->finish($job, $state, $outcome->code, $outcome->providerRef, $uncertain, $next, $now);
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
}
