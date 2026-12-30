<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Dns\DnsEditPlan;
use PaxofiCloud\Application\Domains\Dns\DnsResendResult;
use PaxofiCloud\Application\Domains\Dns\StaffDnsChange;
use PaxofiCloud\Application\Domains\Dns\StaffDnsStore;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Domain\Provisioning\JobState;

/** The MySQL store's rules (PV-360 to PV-363) in memory; MysqlStaffDnsStore is checked against MySQL in StaffDnsIntegrationTest. */
final class InMemoryStaffDnsStore implements StaffDnsStore
{
    public function __construct(private InMemoryDnsZoneStore $zones)
    {
    }

    public function domainNamed(string $name): ?string
    {
        foreach (array_reverse($this->zones->domains->domains, true) as $id => $d) {
            if ($d['name'] === $name) {
                return $id;
            }
        }

        return null;
    }

    public function holder(string $domainId): array
    {
        return ['order_number' => 'PXO-2026-000001', 'owner_name' => 'Ada Obi', 'owner_email' => 'ada@example.test'];
    }

    public function changes(string $domainId, int $limit): array
    {
        $changes = [];
        foreach (array_reverse($this->zones->changes, true) as $id => $c) {
            if ($c['domain'] === $domainId) {
                $changes[] = new StaffDnsChange($id, $c['name'], $c['type']->value, $c['state'], $c['code'], $c['at'], $this->superseded($id));
            }
        }

        return array_slice($changes, 0, $limit);
    }

    public function resend(string $changeId, \DateTimeImmutable $now): DnsResendResult
    {
        $c = $this->zones->changes[$changeId] ?? null;
        $domain = $c === null ? null : $this->zones->domains->find(null, $c['domain']) ?? $this->zones->outside?->find(null, $c['domain']);
        if ($c === null || $domain === null) {
            return new DnsResendResult(DnsResendResult::NOT_FOUND);
        }
        $result = match (true) {
            DnsEditPlan::unavailable($domain, $now) !== null => DnsResendResult::UNAVAILABLE,
            $domain instanceof OwnedDomain && $domain->abuseHold !== null => DnsResendResult::SUSPENDED,
            $c['state'] !== JobState::NeedsStaff => DnsResendResult::NOT_WAITING,
            $this->superseded($changeId) => DnsResendResult::SUPERSEDED,
            default => DnsResendResult::QUEUED,
        };
        if ($result === DnsResendResult::QUEUED) {
            $this->zones->changes[$changeId] = ['state' => $c['state']->to(JobState::Queued), 'attempts' => 0, 'code' => null, 'next' => $now] + $c;
        }

        return new DnsResendResult($result, $domain->accountId, $domain->id);
    }

    private function superseded(string $changeId): bool
    {
        $seen = false;
        $c = $this->zones->changes[$changeId];
        foreach ($this->zones->changes as $id => $other) {
            if ($seen && $other['domain'] === $c['domain'] && $other['name'] === $c['name'] && $other['type'] === $c['type']) {
                return true;
            }
            $seen = $seen || $id === $changeId;
        }

        return false;
    }
}
