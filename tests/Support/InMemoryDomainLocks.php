<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\TransferOut\ClaimedLockRequest;
use PaxofiCloud\Application\Domains\TransferOut\DomainLockState;
use PaxofiCloud\Application\Domains\TransferOut\DomainLockStore;
use PaxofiCloud\Application\Domains\TransferOut\DomainTransferOut;
use PaxofiCloud\Application\Domains\TransferOut\LockRequest;
use PaxofiCloud\Application\Domains\TransferOut\LockRequestResult;
use PaxofiCloud\Application\Domains\TransferOut\NewLockRequest;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutStatus;
use PaxofiCloud\Application\Domains\TransferOut\WatchedDomain;
use PaxofiCloud\Domain\Provisioning\JobState;

/** Lock requests and transfers out in memory, with the same rules as MysqlDomainLocks (PV-274, PV-275, PV-280, PV-281). */
final class InMemoryDomainLocks implements DomainLockStore
{
    /** @var array<string, array{account: string, name: string, registrar: string, simulated: bool, expires: \DateTimeImmutable, order: string}> */
    public array $domains = [];
    /** @var array<string, array{id: string, domain: string, account: string, kind: string, actor: ?string, requested: \DateTimeImmutable, state: JobState, attempts: int, next: ?\DateTimeImmutable, lease: ?string, until: ?\DateTimeImmutable, code: ?string, changed: \DateTimeImmutable}> */
    public array $requests = [];
    /** @var array<string, array{checked: \DateTimeImmutable, started: ?\DateTimeImmutable, left: ?\DateTimeImmutable}> */
    public array $transfers = [];
    /** @var array<string, true> PV-306: domains the daily sync found gone at their registrar */
    public array $gone = [];
    /** @var array<string, true> PV-336: domains on abuse hold */
    public array $held = [];
    /** @var array<string, string> account => owner identity */
    public array $owners = [];
    /** @var array<string, array{email: string, name: string}> account => verified owner contact */
    public array $ownerContacts = [];

    public function domain(string $id, string $account, string $name, string $registrar = 'domainnameapi', bool $simulated = true, string $expires = '2027-06-01T00:00:00Z'): void
    {
        $this->domains[$id] = ['account' => $account, 'name' => $name, 'registrar' => $registrar, 'simulated' => $simulated, 'expires' => new \DateTimeImmutable($expires), 'order' => 'o' . substr($id, 1)];
    }

    public function state(string $accountId, string $domainId, \DateTimeImmutable $now): ?DomainLockState
    {
        $d = $this->domains[$domainId] ?? null;
        if ($d === null || $d['account'] !== $accountId || ($this->transfers[$domainId]['left'] ?? null) !== null) {
            return null;
        }
        $latest = null;
        $open = null;
        $codeOpen = false;
        $today = 0;
        foreach ($this->requests as $r) {
            if ($r['domain'] !== $domainId) {
                continue;
            }
            $isOpen = in_array($r['state'], [JobState::Queued, JobState::Running, JobState::RetryWait], true);
            if ($r['kind'] === LockRequest::AUTH_CODE) {
                $codeOpen = $codeOpen || $isOpen;
                $today += $r['requested'] > $now->modify('-' . DomainTransferOut::WINDOW_SECONDS . ' seconds') ? 1 : 0;
                continue;
            }
            if ($isOpen) {
                $open = $r['kind'];
            }
            if ($r['state'] === JobState::Succeeded && ($latest === null || $r['changed'] >= $latest['changed'])) {
                $latest = $r;
            }
        }

        return new DomainLockState(
            $domainId,
            $accountId,
            $d['name'],
            $d['registrar'],
            $d['simulated'],
            match ($latest['kind'] ?? null) {
                LockRequest::LOCK => DomainLockState::LOCKED,
                LockRequest::UNLOCK => DomainLockState::UNLOCKED,
                default => DomainLockState::UNKNOWN,
            },
            $latest['changed'] ?? null,
            $open,
            $codeOpen,
            $today,
            $this->transfers[$domainId]['started'] ?? null,
        );
    }

    public function add(NewLockRequest $request, array $available, int $limit, int $windowSeconds): LockRequestResult
    {
        $state = $this->state($request->accountId, $request->domainId, $request->now);
        if ($state === null) {
            return new LockRequestResult(LockRequestResult::NOT_FOUND);
        }
        $d = $this->domains[$request->domainId];
        if (!in_array(DomainTransferOut::key($d['registrar'], $d['simulated']), $available, true) || $request->now >= $d['expires']->modify('+30 days')) {
            return new LockRequestResult(LockRequestResult::UNAVAILABLE);
        }
        if (isset($this->gone[$request->domainId]) && $request->kind !== LockRequest::LOCK) {
            return new LockRequestResult(LockRequestResult::CONTACT_SUPPORT);
        }
        if (isset($this->held[$request->domainId]) && $request->kind !== LockRequest::LOCK) {
            return new LockRequestResult(LockRequestResult::SUSPENDED);
        }
        $isCode = $request->kind === LockRequest::AUTH_CODE;
        if ($isCode ? $state->codeOpen : $state->openLockKind !== null) {
            return new LockRequestResult(LockRequestResult::PENDING);
        }
        if (($request->kind === LockRequest::LOCK && $state->lock === DomainLockState::LOCKED) || ($request->kind === LockRequest::UNLOCK && $state->lock === DomainLockState::UNLOCKED)) {
            return new LockRequestResult(LockRequestResult::UNCHANGED);
        }
        $since = $request->now->modify('-' . $windowSeconds . ' seconds');
        $recent = array_values(array_filter($this->requests, static fn (array $r): bool => $r['domain'] === $request->domainId && $r['actor'] !== null
            && $r['requested'] > $since && ($isCode ? $r['kind'] === LockRequest::AUTH_CODE : $r['kind'] !== LockRequest::AUTH_CODE)));
        if ($recent !== [] && count($recent) >= $limit) {
            $oldest = min(array_map(static fn (array $r): int => $r['requested']->getTimestamp(), $recent));

            return new LockRequestResult(LockRequestResult::TOO_MANY, null, max(1, $oldest + $windowSeconds - $request->now->getTimestamp()));
        }

        return new LockRequestResult(LockRequestResult::ADDED, $this->insert($request));
    }

    public function ownerOf(string $accountId): ?string
    {
        return $this->owners[$accountId] ?? null;
    }

    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array
    {
        return [];
    }

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedLockRequest
    {
        foreach ($this->requests as $id => $r) {
            if (in_array($r['state'], [JobState::Queued, JobState::RetryWait], true) && $r['next'] !== null && $r['next'] <= $now) {
                $token = bin2hex(random_bytes(16));
                $this->requests[$id] = ['state' => JobState::Running, 'attempts' => $r['attempts'] + 1, 'lease' => $token, 'until' => $now->modify('+' . $leaseSeconds . ' seconds'), 'next' => null, 'changed' => $now] + $r;
                $d = $this->domains[$r['domain']];
                $owner = $r['kind'] === LockRequest::AUTH_CODE ? ($this->ownerContacts[$r['account']] ?? null) : null;

                return new ClaimedLockRequest($id, $r['kind'], $r['domain'], $r['account'], $d['order'], $d['name'], $d['registrar'], $d['simulated'], $r['attempts'] + 1, $token, $owner['email'] ?? null, $owner['name'] ?? null);
            }
        }

        return null;
    }

    public function finish(ClaimedLockRequest $request, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool
    {
        $r = $this->requests[$request->id] ?? null;
        if ($r === null || $r['state'] !== JobState::Running || $r['lease'] !== $request->leaseToken) {
            return false;
        }
        $this->requests[$request->id] = ['state' => $state, 'code' => $code, 'next' => $nextAttemptAt, 'lease' => null, 'until' => null, 'changed' => $now] + $r;

        return true;
    }

    public function neverLocked(array $available, int $limit): array
    {
        $out = [];
        foreach ($this->domains as $id => $d) {
            if (!in_array(DomainTransferOut::key($d['registrar'], $d['simulated']), $available, true) || ($this->transfers[$id]['left'] ?? null) !== null) {
                continue;
            }
            foreach ($this->requests as $r) {
                if ($r['domain'] === $id && $r['kind'] !== LockRequest::AUTH_CODE) {
                    continue 2;
                }
            }
            $out[] = $this->watched($id, null);
        }

        return array_slice($out, 0, $limit);
    }

    public function unlockedDue(\DateTimeImmutable $checkedBefore, int $limit): array
    {
        $out = [];
        foreach ($this->domains as $id => $d) {
            $state = $this->state($d['account'], $id, $checkedBefore);
            $checked = $this->transfers[$id]['checked'] ?? null;
            if ($state !== null && $state->lock === DomainLockState::UNLOCKED && ($checked === null || $checked < $checkedBefore)) {
                $out[] = $this->watched($id, $state->lockChangedAt);
            }
        }

        return array_slice($out, 0, $limit);
    }

    public function queueLock(string $domainId, string $accountId, \DateTimeImmutable $now): bool
    {
        foreach ($this->requests as $r) {
            if ($r['domain'] === $domainId && $r['kind'] !== LockRequest::AUTH_CODE && in_array($r['state'], [JobState::Queued, JobState::Running, JobState::RetryWait], true)) {
                return false;
            }
        }
        $this->insert(new NewLockRequest($domainId, $accountId, LockRequest::LOCK, null, $now));

        return true;
    }

    public function checked(string $domainId, string $accountId, string $status, \DateTimeImmutable $now): bool
    {
        $t = $this->transfers[$domainId] ?? ['checked' => $now, 'started' => null, 'left' => null];
        $t['checked'] = $now;
        $changed = false;
        if ($status === TransferOutStatus::PENDING && $t['started'] === null && $t['left'] === null) {
            [$t['started'], $changed] = [$now, true];
        } elseif ($status === TransferOutStatus::GONE && $t['left'] === null) {
            [$t['left'], $changed] = [$now, true];
        } elseif ($status === TransferOutStatus::NONE && $t['started'] !== null && $t['left'] === null) {
            [$t['started'], $changed] = [null, true];
        }
        $this->transfers[$domainId] = $t;

        return $changed;
    }

    /** Test helper: the request succeeded at $at. */
    public function succeed(string $requestId, \DateTimeImmutable $at): void
    {
        $this->requests[$requestId] = ['state' => JobState::Succeeded, 'next' => null, 'changed' => $at] + $this->requests[$requestId];
    }

    private function insert(NewLockRequest $request): string
    {
        $id = bin2hex(random_bytes(16));
        $this->requests[$id] = [
            'id' => $id, 'domain' => $request->domainId, 'account' => $request->accountId, 'kind' => $request->kind, 'actor' => $request->actorId,
            'requested' => $request->now, 'state' => JobState::Queued, 'attempts' => 0, 'next' => $request->now, 'lease' => null, 'until' => null, 'code' => null, 'changed' => $request->now,
        ];

        return $id;
    }

    private function watched(string $id, ?\DateTimeImmutable $unlockedAt): WatchedDomain
    {
        $d = $this->domains[$id];
        $owner = $this->ownerContacts[$d['account']] ?? null;

        return new WatchedDomain($id, $d['account'], $d['name'], $d['registrar'], $d['simulated'], $unlockedAt, $this->transfers[$id]['started'] ?? null, $owner['email'] ?? null, $owner['name'] ?? null);
    }
}
