<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Abuse\AbuseHoldResult;
use PaxofiCloud\Application\Domains\Abuse\AbuseHoldView;
use PaxofiCloud\Application\Domains\Abuse\DomainAbuseHoldStore;

/** Abuse holds for unit tests (PV-336 to PV-338); mirrors MysqlDomainAbuseHoldStore's checks. */
final class InMemoryDomainAbuseHoldStore implements DomainAbuseHoldStore
{
    /** @var array<string, array{account: string, name: string, email: ?string, owner: ?string}> */
    private array $domains = [];
    /** @var array<string, AbuseHoldView> domain => open hold */
    public array $open = [];
    /** @var list<array{domain: string, hold: string, by: string, reason: string}> */
    public array $released = [];

    public function domain(string $id, string $accountId, string $name, ?string $ownerEmail = 'owner@example.com', ?string $ownerName = 'Ada Owner'): void
    {
        $this->domains[$id] = ['account' => $accountId, 'name' => $name, 'email' => $ownerEmail, 'owner' => $ownerName];
    }

    public function place(string $domainId, string $category, string $reason, string $staffId, \DateTimeImmutable $now): AbuseHoldResult
    {
        if (!isset($this->domains[$domainId])) {
            return new AbuseHoldResult(AbuseHoldResult::NOT_FOUND);
        }
        if (isset($this->open[$domainId])) {
            return $this->result(AbuseHoldResult::ALREADY_HELD, $domainId);
        }
        $id = bin2hex(random_bytes(16));
        $this->open[$domainId] = new AbuseHoldView($id, $category, $reason, $staffId, $now);

        return $this->result(AbuseHoldResult::DONE, $domainId, $id, $category);
    }

    public function recordRegistrarHold(string $domainId, string $staffId, \DateTimeImmutable $now): AbuseHoldResult
    {
        if (!isset($this->domains[$domainId])) {
            return new AbuseHoldResult(AbuseHoldResult::NOT_FOUND);
        }
        $hold = $this->open[$domainId] ?? null;
        if ($hold === null) {
            return $this->result(AbuseHoldResult::NOT_HELD, $domainId);
        }
        if ($hold->registrarHoldAt !== null) {
            return $this->result(AbuseHoldResult::ALREADY_RECORDED, $domainId, $hold->id, $hold->category);
        }
        $this->open[$domainId] = new AbuseHoldView($hold->id, $hold->category, $hold->reason, $hold->placedBy, $hold->placedAt, $staffId, $now);

        return $this->result(AbuseHoldResult::DONE, $domainId, $hold->id, $hold->category);
    }

    public function release(string $domainId, string $reason, string $staffId, \DateTimeImmutable $now): AbuseHoldResult
    {
        if (!isset($this->domains[$domainId])) {
            return new AbuseHoldResult(AbuseHoldResult::NOT_FOUND);
        }
        $hold = $this->open[$domainId] ?? null;
        if ($hold === null) {
            return $this->result(AbuseHoldResult::NOT_HELD, $domainId);
        }
        if ($hold->placedBy === $staffId) {
            return $this->result(AbuseHoldResult::SAME_STAFF, $domainId, $hold->id, $hold->category);
        }
        unset($this->open[$domainId]);
        $this->released[] = ['domain' => $domainId, 'hold' => $hold->id, 'by' => $staffId, 'reason' => $reason];

        return $this->result(AbuseHoldResult::DONE, $domainId, $hold->id, $hold->category);
    }

    public function open(string $domainId): ?AbuseHoldView
    {
        return $this->open[$domainId] ?? null;
    }

    private function result(string $result, string $domainId, ?string $holdId = null, ?string $category = null): AbuseHoldResult
    {
        $d = $this->domains[$domainId];

        return new AbuseHoldResult($result, $holdId, $d['account'], $d['name'], $category, $d['email'], $d['owner']);
    }
}
