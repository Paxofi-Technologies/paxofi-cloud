<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewCandidate;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewChoice;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewOutcome;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewStatus;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenewStore;

/** Auto-renew choices and runs in memory, with the same once-a-day claim as MySQL. */
final class InMemoryDomainAutoRenewStore implements DomainAutoRenewStore
{
    /** @var list<array{id: string, domain: string, account: string, actor: string, enabled: bool, terms: string, at: \DateTimeImmutable}> */
    public array $choices = [];
    /** @var array<string, array{domain: string, expires: string, day: string, outcome: string, order: ?string, finished: ?\DateTimeImmutable}> */
    public array $runs = [];
    /** @var list<AutoRenewCandidate> what `due` would select before the run-today filter */
    public array $candidates = [];
    /** @var array<string, string> order id => number, for statuses */
    public array $orderNumbers = [];
    /** @var array<string, string> domain id => account id, for statuses */
    public array $domainAccounts = [];
    public bool $failClaim = false;

    public function current(string $domainId): ?AutoRenewChoice
    {
        $latest = null;
        foreach ($this->choices as $choice) {
            if ($choice['domain'] === $domainId) {
                $latest = $choice;
            }
        }

        return $latest === null ? null : new AutoRenewChoice($latest['enabled'], $latest['actor'], $latest['terms'], $latest['at']);
    }

    public function record(string $id, string $domainId, string $accountId, string $actorId, bool $enabled, string $termsVersion, \DateTimeImmutable $at): void
    {
        $this->choices[] = ['id' => $id, 'domain' => $domainId, 'account' => $accountId, 'actor' => $actorId, 'enabled' => $enabled, 'terms' => $termsVersion, 'at' => $at];
    }

    public function statuses(string $accountId, array $domainIds): array
    {
        $statuses = [];
        foreach ($domainIds as $id) {
            if (($this->domainAccounts[$id] ?? $accountId) !== $accountId) {
                continue;
            }
            $last = null;
            foreach ($this->runs as $run) {
                if ($run['domain'] === $id && $run['finished'] !== null) {
                    $last = $run;
                }
            }
            $statuses[$id] = new AutoRenewStatus(
                $this->current($id)?->enabled ?? false,
                $last['outcome'] ?? null,
                $last === null || $last['order'] === null ? null : ($this->orderNumbers[$last['order']] ?? null),
                $last['finished'] ?? null,
            );
        }

        return $statuses;
    }

    public function due(\DateTimeImmutable $now, int $withinDays, int $limit): array
    {
        $day = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        $due = [];
        foreach ($this->candidates as $candidate) {
            foreach ($this->runs as $run) {
                if ($run['domain'] === $candidate->domainId && $run['expires'] === $candidate->expiresAt->format('U') && $run['day'] === $day) {
                    continue 2;
                }
            }
            $due[] = $candidate;
        }

        return array_slice($due, 0, $limit);
    }

    public function claim(string $domainId, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now): ?string
    {
        if ($this->failClaim) {
            return null;
        }
        $day = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        foreach ($this->runs as $run) {
            if ($run['domain'] === $domainId && $run['expires'] === $expiresAt->format('U') && $run['day'] === $day) {
                return null;
            }
        }
        $id = bin2hex(random_bytes(16));
        $this->runs[$id] = ['domain' => $domainId, 'expires' => $expiresAt->format('U'), 'day' => $day, 'outcome' => AutoRenewOutcome::STARTED, 'order' => null, 'finished' => null];

        return $id;
    }

    public function finish(string $runId, string $outcome, ?string $orderId, \DateTimeImmutable $now, ?\Closure $email): void
    {
        if (!isset($this->runs[$runId]) || $this->runs[$runId]['finished'] !== null) {
            return;
        }
        $this->runs[$runId]['outcome'] = $outcome;
        $this->runs[$runId]['order'] = $orderId;
        $this->runs[$runId]['finished'] = $now;
        if ($email !== null) {
            $email();
        }
    }

    public function hadOutcome(string $domainId, \DateTimeImmutable $expiresAt, string $outcome, string $exceptRunId): bool
    {
        foreach ($this->runs as $id => $run) {
            if ($id !== $exceptRunId && $run['domain'] === $domainId && $run['expires'] === $expiresAt->format('U') && $run['outcome'] === $outcome) {
                return true;
            }
        }

        return false;
    }
}
