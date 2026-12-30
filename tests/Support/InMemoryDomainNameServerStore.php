<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\NameServers\ClaimedNameServerChange;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerStore;
use PaxofiCloud\Application\Domains\NameServers\NameServerHosts;
use PaxofiCloud\Application\Domains\NameServers\NameServerRequestResult;
use PaxofiCloud\Application\Domains\NameServers\NewNameServerChange;
use PaxofiCloud\Application\Domains\NameServers\ReclaimedNameServerChange;
use PaxofiCloud\Domain\Domains\RenewalWindow;
use PaxofiCloud\Domain\Provisioning\JobState;

/** The MySQL store's rules (PV-165, PV-169, PV-170) in memory; MysqlDomainNameServerStore is checked against MySQL in DomainNameServersIntegrationTest. */
final class InMemoryDomainNameServerStore implements DomainNameServerStore
{
    public function __construct(public InMemoryDomainPrivacyStore $domains)
    {
    }

    public function add(NewNameServerChange $change, int $limit, int $windowSeconds): NameServerRequestResult
    {
        $domain = $this->domains->find($change->accountId, $change->domainId);
        if ($domain === null) {
            return new NameServerRequestResult(NameServerRequestResult::NOT_FOUND);
        }
        $result = static fn (string $r, int $retry = 0): NameServerRequestResult => new NameServerRequestResult($r, null, $domain->accountId, $retry);
        if ($domain->abuseHold !== null) {
            return $result(NameServerRequestResult::SUSPENDED);
        }
        if ($domain->nameServersUnchangeable !== null || $change->now >= RenewalWindow::graceEnds($domain->expiresAt, $domain->graceDays)) {
            return $result(NameServerRequestResult::UNAVAILABLE);
        }
        if ($domain->nameServerChangeOpen()) {
            return $result(NameServerRequestResult::PENDING);
        }
        if ($domain->nameServers !== null && NameServerHosts::same($domain->nameServers, $change->hosts)) {
            return $result(NameServerRequestResult::UNCHANGED);
        }
        $since = $change->now->getTimestamp() - $windowSeconds;
        $recent = array_filter($this->domains->nameServerChanges, static fn (array $c): bool => $c['domain'] === $change->domainId && $c['at']->getTimestamp() > $since);
        if (count($recent) >= $limit) {
            $oldest = PHP_INT_MAX;
            foreach ($recent as $c) {
                $oldest = min($oldest, $c['at']->getTimestamp());
            }

            return $result(NameServerRequestResult::TOO_MANY, max(1, $oldest + $windowSeconds - $change->now->getTimestamp()));
        }
        $id = bin2hex(random_bytes(16));
        $this->domains->nameServerChanges[$id] = [
            'domain' => $change->domainId, 'account' => $domain->accountId, 'hosts' => $change->hosts, 'actor' => $change->actorId, 'at' => $change->now,
            'state' => JobState::Queued, 'attempts' => 0, 'next' => $change->now, 'token' => null, 'until' => null, 'code' => null,
        ];

        return new NameServerRequestResult(NameServerRequestResult::ADDED, $id, $domain->accountId);
    }

    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array
    {
        $reclaimed = [];
        foreach ($this->domains->nameServerChanges as $id => $c) {
            if ($c['state'] !== JobState::Running || $c['until'] === null || $c['until'] >= $now) {
                continue;
            }
            $state = $c['attempts'] >= $maxAttempts ? JobState::NeedsStaff : JobState::RetryWait;
            $this->domains->nameServerChanges[$id] = ['state' => $state, 'code' => 'worker_lost', 'next' => $state === JobState::RetryWait ? $now : null, 'token' => null, 'until' => null] + $c;
            $reclaimed[] = new ReclaimedNameServerChange($id, $c['account'], $this->domains->domains[$c['domain']]['order'], $state === JobState::NeedsStaff);
        }

        return $reclaimed;
    }

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedNameServerChange
    {
        foreach ($this->domains->nameServerChanges as $id => $c) {
            if (!in_array($c['state'], [JobState::Queued, JobState::RetryWait], true) || $c['next'] === null || $c['next'] > $now) {
                continue;
            }
            $token = bin2hex(random_bytes(16));
            $attempt = $c['attempts'] + 1;
            $this->domains->nameServerChanges[$id] = ['state' => JobState::Running, 'attempts' => $attempt, 'token' => $token, 'until' => $now->modify('+' . $leaseSeconds . ' seconds'), 'next' => null] + $c;
            $d = $this->domains->domains[$c['domain']];

            return new ClaimedNameServerChange($id, $c['domain'], $c['account'], $d['order'], $d['name'], $d['registrar'], $d['simulated'], $c['hosts'], $attempt, $token, $c['actor'] === ClaimedNameServerChange::SYSTEM);
        }

        return null;
    }

    public function finish(ClaimedNameServerChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool
    {
        JobState::Running->to($state);
        $c = $this->domains->nameServerChanges[$change->id] ?? null;
        if ($c === null || $c['state'] !== JobState::Running || $c['token'] !== $change->leaseToken) {
            return false;
        }
        $this->domains->nameServerChanges[$change->id] = ['state' => $state, 'code' => $code, 'next' => $nextAttemptAt, 'token' => null, 'until' => null] + $c;

        return true;
    }
}
