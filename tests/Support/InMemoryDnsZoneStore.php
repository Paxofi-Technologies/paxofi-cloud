<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Dns\ClaimedDnsChange;
use PaxofiCloud\Application\Domains\Dns\DnsChangeStatus;
use PaxofiCloud\Application\Domains\Dns\DnsEdit;
use PaxofiCloud\Application\Domains\Dns\DnsEditPlan;
use PaxofiCloud\Application\Domains\Dns\DnsEditResult;
use PaxofiCloud\Application\Domains\Dns\DnsZoneStore;
use PaxofiCloud\Application\Domains\Dns\EmailSetupEdit;
use PaxofiCloud\Application\Domains\Dns\ReclaimedDnsChange;
use PaxofiCloud\Application\Domains\Dns\ZoneRecord;
use PaxofiCloud\Application\Domains\Dns\ZoneHolder;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Provisioning\JobState;

/** The MySQL store's rules (DM-2, DM-14 to DM-16, DM-1) in memory; MysqlDnsZoneStore is checked against MySQL in DomainDnsIntegrationTest. */
final class InMemoryDnsZoneStore implements DnsZoneStore
{
    /** @var array<string, array{domain: string, account: string, record: DnsRecord}> in the order they were added */
    public array $records = [];
    /** @var array<string, array{domain: string, account: string, name: string, type: RecordType, actor: string, at: \DateTimeImmutable, state: JobState, attempts: int, next: ?\DateTimeImmutable, token: ?string, until: ?\DateTimeImmutable, code: ?string}> */
    public array $changes = [];

    public function __construct(public InMemoryDomainPrivacyStore $domains, public ?InMemoryOutsideDomainStore $outside = null)
    {
    }

    private function own(string $accountId, string $domainId): ?ZoneHolder
    {
        return $this->domains->find($accountId, $domainId) ?? $this->outside?->find($accountId, $domainId);
    }

    public function records(string $domainId): array
    {
        $records = [];
        foreach ($this->records as $id => $r) {
            if ($r['domain'] === $domainId) {
                $records[] = new ZoneRecord($id, $r['record']);
            }
        }

        return $records;
    }

    public function status(string $domainId): DnsChangeStatus
    {
        $pending = false;
        $problem = null;
        $succeeded = [];
        // Newest first: a set's later success clears an earlier failure.
        foreach (array_reverse($this->changes, true) as $c) {
            if ($c['domain'] !== $domainId) {
                continue;
            }
            $set = $c['name'] . '|' . $c['type']->value;
            $pending = $pending || in_array($c['state'], [JobState::Queued, JobState::Running, JobState::RetryWait], true);
            if ($c['state'] === JobState::Succeeded) {
                $succeeded[$set] = true;
            } elseif ($problem === null && !isset($succeeded[$set]) && in_array($c['state'], [JobState::Failed, JobState::NeedsStaff], true)) {
                $problem = $c['state'] === JobState::Failed ? DnsChangeStatus::FAILED : DnsChangeStatus::NEEDS_STAFF;
            }
        }

        return new DnsChangeStatus($pending, $problem);
    }

    public function apply(DnsEdit $edit, int $maxRecords, int $limit, int $windowSeconds): DnsEditResult
    {
        $domain = $this->own($edit->accountId, $edit->domainId);
        if ($domain === null) {
            return new DnsEditResult(DnsEditResult::NOT_FOUND);
        }
        $plan = DnsEditPlan::decide($domain, $this->records($domain->id), $edit, $maxRecords);
        if ($plan->refusal !== null) {
            return new DnsEditResult($plan->refusal);
        }
        $wait = $this->throttled($domain, count($plan->sets), $limit, $windowSeconds, $edit->now);
        if ($wait > 0) {
            return new DnsEditResult(DnsEditResult::TOO_MANY, retryAfter: $wait);
        }
        $recordId = $plan->replaced === null ? bin2hex(random_bytes(16)) : $plan->replaced->id;
        if ($plan->written === null) {
            unset($this->records[$recordId]);
        } else {
            $this->write($domain, $recordId, $plan->written);
        }

        return new DnsEditResult(DnsEditResult::APPLIED, $recordId, $this->queue($domain, $edit->actorId, $plan->sets, $edit->now));
    }

    public function applyEmailSetup(EmailSetupEdit $edit, int $maxRecords, int $limit, int $windowSeconds): DnsEditResult
    {
        $domain = $this->own($edit->accountId, $edit->domainId);
        if ($domain === null) {
            return new DnsEditResult(DnsEditResult::NOT_FOUND);
        }
        $plan = $edit->planFor($domain, $this->records($domain->id), $maxRecords);
        $refusal = $edit->refusal($plan);
        if ($refusal !== null) {
            return new DnsEditResult($refusal);
        }
        $wait = $this->throttled($domain, count($plan->sets()), $limit, $windowSeconds, $edit->now);
        if ($wait > 0) {
            return new DnsEditResult(DnsEditResult::TOO_MANY, retryAfter: $wait);
        }
        foreach ($plan->removed as $z) {
            unset($this->records[$z->id]);
        }
        if ($plan->changed !== null) {
            $this->write($domain, $plan->changed[0]->id, $plan->changed[1]);
        }
        foreach ($plan->added as $record) {
            $this->write($domain, bin2hex(random_bytes(16)), $record);
        }

        return new DnsEditResult(DnsEditResult::APPLIED, changeIds: $this->queue($domain, $edit->actorId, $plan->sets(), $edit->now), emailPlan: $plan);
    }

    private function throttled(ZoneHolder $domain, int $sets, int $limit, int $windowSeconds, \DateTimeImmutable $now): int
    {
        $since = $now->getTimestamp() - $windowSeconds;
        $recent = array_filter($this->changes, static fn (array $c): bool => $c['account'] === $domain->accountId && $c['at']->getTimestamp() > $since);
        if (count($recent) + $sets <= $limit) {
            return 0;
        }
        $oldest = $now->getTimestamp();
        foreach ($recent as $c) {
            $oldest = min($oldest, $c['at']->getTimestamp());
        }

        return max(1, $oldest + $windowSeconds - $now->getTimestamp());
    }

    private function write(ZoneHolder $domain, string $recordId, DnsRecord $written): void
    {
        $this->records[$recordId] = ['domain' => $domain->id, 'account' => $domain->accountId, 'record' => $written];
        foreach ($this->records as $id => $r) {
            if ($r['domain'] === $domain->id && $r['record']->sameSet($written)) {
                $this->records[$id]['record'] = $r['record']->withTtl($written->ttl);
            }
        }
    }

    /**
     * @param list<array{0: string, 1: RecordType}> $sets
     * @return list<string>
     */
    private function queue(ZoneHolder $domain, string $actorId, array $sets, \DateTimeImmutable $now): array
    {
        $changeIds = [];
        foreach ($sets as [$name, $type]) {
            $id = bin2hex(random_bytes(16));
            $this->changes[$id] = [
                'domain' => $domain->id, 'account' => $domain->accountId, 'name' => $name, 'type' => $type, 'actor' => $actorId, 'at' => $now,
                'state' => JobState::Queued, 'attempts' => 0, 'next' => $now, 'token' => null, 'until' => null, 'code' => null,
            ];
            $changeIds[] = $id;
        }

        return $changeIds;
    }

    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array
    {
        $reclaimed = [];
        foreach ($this->changes as $id => $c) {
            if ($c['state'] !== JobState::Running || $c['until'] === null || $c['until'] >= $now) {
                continue;
            }
            $state = $c['attempts'] >= $maxAttempts ? JobState::NeedsStaff : JobState::RetryWait;
            JobState::Running->to($state);
            $this->changes[$id] = ['state' => $state, 'code' => 'worker_lost', 'next' => $state === JobState::RetryWait ? $now : null, 'token' => null, 'until' => null] + $c;
            $reclaimed[] = new ReclaimedDnsChange($id, $c['domain'], $c['account'], $this->order($c['domain']), $state === JobState::NeedsStaff);
        }

        return $reclaimed;
    }

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedDnsChange
    {
        $running = [];
        foreach ($this->changes as $c) {
            if ($c['state'] === JobState::Running) {
                $running[$c['domain'] . '|' . $c['name'] . '|' . $c['type']->value] = true;
            }
        }
        $due = array_filter(
            $this->changes,
            static fn (array $c): bool => in_array($c['state'], [JobState::Queued, JobState::RetryWait], true) && $c['next'] !== null && $c['next'] <= $now
                && !isset($running[$c['domain'] . '|' . $c['name'] . '|' . $c['type']->value]),
        );
        uasort($due, static fn (array $a, array $b): int => $a['next'] <=> $b['next']);
        $id = array_key_first($due);
        if ($id === null) {
            return null;
        }
        $c = $this->changes[$id];
        $c['state']->to(JobState::Running);
        $token = bin2hex(random_bytes(16));
        $attempt = $c['attempts'] + 1;
        $this->changes[$id] = ['state' => JobState::Running, 'attempts' => $attempt, 'token' => $token, 'until' => $now->modify('+' . $leaseSeconds . ' seconds'), 'next' => null] + $c;
        $x = $this->outside?->find(null, $c['domain']);
        $d = $this->domains->domains[$c['domain']] ?? ($x === null ? null : ['order' => $x->id, 'name' => $x->name, 'simulated' => $x->simulated]) ?? throw new \LogicException('Unknown domain.');

        return new ClaimedDnsChange($id, $c['domain'], $c['account'], $d['order'], $d['name'], $d['simulated'], $c['name'], $c['type'], $attempt, $token);
    }

    public function recordSet(string $domainId, string $name, RecordType $type): array
    {
        $records = [];
        foreach ($this->records as $r) {
            if ($r['domain'] === $domainId && $r['record']->name === $name && $r['record']->type === $type) {
                $records[] = $r['record'];
            }
        }
        usort($records, static fn (DnsRecord $a, DnsRecord $b): int => strcmp($a->content, $b->content));

        return $records;
    }

    public function finish(ClaimedDnsChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool
    {
        JobState::Running->to($state);
        $c = $this->changes[$change->id] ?? null;
        if ($c === null || $c['state'] !== JobState::Running || $c['token'] !== $change->leaseToken) {
            return false;
        }
        $this->changes[$change->id] = ['state' => $state, 'code' => $code, 'next' => $nextAttemptAt, 'token' => null, 'until' => null] + $c;

        return true;
    }

    private function order(string $domainId): string
    {
        return ($this->domains->domains[$domainId] ?? throw new \LogicException('Unknown domain.'))['order'];
    }
}
