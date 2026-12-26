<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Abuse\AbuseHoldView;
use PaxofiCloud\Application\Domains\NameServers\NameServerChangeView;
use PaxofiCloud\Application\Domains\NameServers\NameServerHosts;
use PaxofiCloud\Application\Domains\Privacy\ClaimedPrivacyChange;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Application\Domains\Privacy\NewPrivacyChange;
use PaxofiCloud\Application\Domains\Privacy\OpenRenewal;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Domains\Privacy\PrivacyChangeView;
use PaxofiCloud\Application\Domains\Privacy\PrivacyRequestResult;
use PaxofiCloud\Application\Domains\Privacy\ReclaimedPrivacyChange;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/** The MySQL store's rules (PV-113, PV-117, PV-118, PV-122) in memory; MysqlDomainPrivacyStore is checked against MySQL in DomainPrivacyIntegrationTest. */
final class InMemoryDomainPrivacyStore implements DomainPrivacyStore
{
    /** @var array<string, array{account: string, order: string, name: string, registrar: string, simulated: bool, registered: WhoisPrivacy, offered: bool}> */
    public array $domains = [];
    /** @var array<string, array{domain: string, account: string, privacy: WhoisPrivacy, by: string, actor: string, reason: ?string, consent: ?\DateTimeImmutable, at: \DateTimeImmutable, state: JobState, attempts: int, next: ?\DateTimeImmutable, token: ?string, until: ?\DateTimeImmutable, code: ?string}> */
    public array $changes = [];
    /** @var array<string, \DateTimeImmutable> renewal tests: domain id => current expiry */
    public array $expiry = [];
    /** @var array<string, int> domain id => grace days */
    public array $graceDays = [];
    /** @var array<string, int> domain id => redemption days */
    public array $redemptionDays = [];
    /** @var array<string, array{expires: \DateTimeImmutable, at: \DateTimeImmutable, actor: string, account: string}> PV-230: restore requests, domain id => the newest */
    public array $restoreRequests = [];
    /** @var array<string, \DateTimeImmutable> PV-305: domain id => a registrar expiry read in the last 72 hours */
    public array $registryExpiry = [];
    /** @var array<string, true> THREAT-MODEL-EXISTING-DOMAINS.md ED-16: domains without an order */
    public array $existing = [];
    /** @var array<string, true> PV-306: domains the daily sync found gone at their registrar */
    public array $gone = [];
    /** @var array<string, AbuseHoldView> PV-336: domains on abuse hold */
    public array $held = [];
    /** @var array<string, OpenRenewal> domain id => open renewal order */
    public array $openRenewals = [];
    /**
     * Name server changes, written by InMemoryDomainNameServerStore (PV-173).
     *
     * @var array<string, array{domain: string, account: string, hosts: list<string>, actor: string, at: \DateTimeImmutable, state: JobState, attempts: int, next: ?\DateTimeImmutable, token: ?string, until: ?\DateTimeImmutable, code: ?string}>
     */
    public array $nameServerChanges = [];

    public function domain(string $id, string $account, string $name, string $registrar = 'spaceship', WhoisPrivacy $registered = WhoisPrivacy::Private, bool $offered = true, bool $simulated = false, string $order = 'c1000000000000000000000000000001'): void
    {
        $this->domains[$id] = ['account' => $account, 'order' => $order, 'name' => $name, 'registrar' => $registrar, 'simulated' => $simulated, 'registered' => $registered, 'offered' => $offered];
    }

    public function forAccount(string $accountId, int $limit, int $offset): array
    {
        $ids = array_keys(array_filter($this->domains, static fn (array $d): bool => $d['account'] === $accountId));

        return array_map(fn (string $id): OwnedDomain => $this->owned($id), array_slice($ids, $offset, $limit));
    }

    public function find(?string $accountId, string $domainId): ?OwnedDomain
    {
        $domain = $this->domains[$domainId] ?? null;
        if ($domain === null || ($accountId !== null && $domain['account'] !== $accountId)) {
            return null;
        }

        return $this->owned($domainId);
    }

    public function forOrder(string $orderId): array
    {
        $ids = array_keys(array_filter($this->domains, static fn (array $d): bool => $d['order'] === $orderId));

        return array_map(fn (string $id): OwnedDomain => $this->owned($id), $ids);
    }

    public function add(NewPrivacyChange $change, int $customerLimit, int $windowSeconds): PrivacyRequestResult
    {
        $domain = $this->find($change->accountId, $change->domainId);
        if ($domain === null) {
            return new PrivacyRequestResult(PrivacyRequestResult::NOT_FOUND);
        }
        $result = static fn (string $r, int $retry = 0): PrivacyRequestResult => new PrivacyRequestResult($r, null, $domain->accountId, $domain->orderId, $retry);
        if ($domain->abuseHold !== null) {
            return $result(PrivacyRequestResult::SUSPENDED);
        }
        if ($domain->unchangeable !== null) {
            return $result(PrivacyRequestResult::UNAVAILABLE);
        }
        if ($domain->changeOpen()) {
            return $result(PrivacyRequestResult::PENDING);
        }
        if ($domain->privacy === $change->privacy) {
            return $result(PrivacyRequestResult::UNCHANGED);
        }
        if ($change->requestedBy === NewPrivacyChange::CUSTOMER) {
            $since = $change->now->getTimestamp() - $windowSeconds;
            $recent = array_filter($this->changes, static fn (array $c): bool => $c['domain'] === $change->domainId && $c['by'] === NewPrivacyChange::CUSTOMER && $c['at']->getTimestamp() > $since);
            if (count($recent) >= $customerLimit) {
                $oldest = PHP_INT_MAX;
                foreach ($recent as $c) {
                    $oldest = min($oldest, $c['at']->getTimestamp());
                }

                return $result(PrivacyRequestResult::TOO_MANY, max(1, $oldest + $windowSeconds - $change->now->getTimestamp()));
            }
        }
        $id = bin2hex(random_bytes(16));
        $this->changes[$id] = [
            'domain' => $change->domainId, 'account' => $domain->accountId, 'privacy' => $change->privacy, 'by' => $change->requestedBy,
            'actor' => $change->actorId, 'reason' => $change->reason, 'consent' => $change->consentAt, 'at' => $change->now,
            'state' => JobState::Queued, 'attempts' => 0, 'next' => $change->now, 'token' => null, 'until' => null, 'code' => null,
        ];

        return new PrivacyRequestResult(PrivacyRequestResult::ADDED, $id, $domain->accountId, $domain->orderId);
    }

    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array
    {
        $reclaimed = [];
        foreach ($this->changes as $id => $c) {
            if ($c['state'] !== JobState::Running || $c['until'] === null || $c['until'] >= $now) {
                continue;
            }
            $state = $c['attempts'] >= $maxAttempts ? JobState::NeedsStaff : JobState::RetryWait;
            $this->changes[$id] = ['state' => $state, 'code' => 'worker_lost', 'next' => $state === JobState::RetryWait ? $now : null, 'token' => null, 'until' => null] + $c;
            $reclaimed[] = new ReclaimedPrivacyChange($id, $c['account'], $this->domains[$c['domain']]['order'], $state === JobState::NeedsStaff);
        }

        return $reclaimed;
    }

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedPrivacyChange
    {
        foreach ($this->changes as $id => $c) {
            if (!in_array($c['state'], [JobState::Queued, JobState::RetryWait], true) || $c['next'] === null || $c['next'] > $now) {
                continue;
            }
            $token = bin2hex(random_bytes(16));
            $attempt = $c['attempts'] + 1;
            $this->changes[$id] = ['state' => JobState::Running, 'attempts' => $attempt, 'token' => $token, 'until' => $now->modify('+' . $leaseSeconds . ' seconds'), 'next' => null] + $c;
            $d = $this->domains[$c['domain']];

            return new ClaimedPrivacyChange($id, $c['domain'], $c['account'], $d['order'], $d['name'], $d['registrar'], $d['simulated'], $c['privacy'], $attempt, $token);
        }

        return null;
    }

    public function finish(ClaimedPrivacyChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool
    {
        JobState::Running->to($state);
        $c = $this->changes[$change->id] ?? null;
        if ($c === null || $c['state'] !== JobState::Running || $c['token'] !== $change->leaseToken) {
            return false;
        }
        $this->changes[$change->id] = ['state' => $state, 'code' => $code, 'next' => $nextAttemptAt, 'token' => null, 'until' => null] + $c;

        return true;
    }

    private function owned(string $id): OwnedDomain
    {
        $d = $this->domains[$id];
        $dot = strpos($d['name'], '.');
        $tld = $dot === false ? $d['name'] : substr($d['name'], $dot + 1);
        $mine = array_filter($this->changes, static fn (array $c): bool => $c['domain'] === $id);
        $latestId = array_key_last($mine);
        $succeeded = array_filter($mine, static fn (array $c): bool => $c['state'] === JobState::Succeeded);
        $last = $succeeded === [] ? null : $succeeded[array_key_last($succeeded)];
        $privacy = match (true) {
            WhoisPrivacy::byRegistry($tld) => WhoisPrivacy::Private,
            $last !== null => $last['privacy'],
            default => $d['registered'],
        };
        $latest = $latestId === null ? null : new PrivacyChangeView($latestId, $mine[$latestId]['privacy'], $mine[$latestId]['state'], $mine[$latestId]['code'], $mine[$latestId]['at']);
        $ns = array_filter($this->nameServerChanges, static fn (array $c): bool => $c['domain'] === $id);
        $nsLatestId = array_key_last($ns);
        $nsDone = array_filter($ns, static fn (array $c): bool => $c['state'] === JobState::Succeeded);
        $nsCurrent = $nsDone === [] ? null : $nsDone[array_key_last($nsDone)]['hosts'];
        $nsLatest = $nsLatestId === null ? null : new NameServerChangeView($nsLatestId, $ns[$nsLatestId]['hosts'], $ns[$nsLatestId]['state'], $ns[$nsLatestId]['code'], $ns[$nsLatestId]['at']);

        return new OwnedDomain(
            $id,
            $d['account'],
            $d['order'],
            $d['name'],
            $d['registrar'],
            $d['simulated'],
            $this->expiry[$id] ?? new \DateTimeImmutable('2027-12-01T00:00:00Z'),
            $privacy,
            WhoisPrivacy::unchangeableReason($d['registrar'], $tld, $d['offered']),
            $latest,
            $this->graceDays[$id] ?? 30,
            $this->openRenewals[$id] ?? null,
            $nsCurrent,
            $nsLatest,
            NameServerHosts::unchangeableReason($d['registrar']),
            $this->redemptionDays[$id] ?? 30,
            $this->restoreRequestedFor($id),
            $this->registryExpiry[$id] ?? null,
            isset($this->gone[$id]),
            $this->held[$id] ?? null,
            existing: isset($this->existing[$id]),
        );
    }

    /** PV-230: only a request for the domain's current expiry counts. */
    private function restoreRequestedFor(string $id): ?\DateTimeImmutable
    {
        $request = $this->restoreRequests[$id] ?? null;
        $expiry = $this->expiry[$id] ?? new \DateTimeImmutable('2027-12-01T00:00:00Z');

        return $request !== null && $request['expires']->format('U.u') === $expiry->format('U.u') ? $request['at'] : null;
    }
}
