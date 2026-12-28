<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Contacts\ClaimedContactChange;
use PaxofiCloud\Application\Domains\Contacts\ContactChangeRequestResult;
use PaxofiCloud\Application\Domains\Contacts\ContactChangeView;
use PaxofiCloud\Application\Domains\Contacts\DomainContact;
use PaxofiCloud\Application\Domains\Contacts\DomainContacts;
use PaxofiCloud\Application\Domains\Contacts\DomainContactState;
use PaxofiCloud\Application\Domains\Contacts\DomainContactStore;
use PaxofiCloud\Application\Domains\Contacts\NewContactChange;
use PaxofiCloud\Domain\Provisioning\JobState;

/** The same rules as MysqlDomainContactStore, in memory. */
final class InMemoryDomainContactStore implements DomainContactStore
{
    /** @var array<string, array{account: string, name: string, registrar: string, simulated: bool, invoice: ?DomainContact, held: bool, left: bool}> */
    public array $domains = [];
    /** @var array<string, array{domain: string, account: string, contact: DomainContact, state: JobState, code: ?string, attempts: int, next: ?\DateTimeImmutable, token: ?string, until: ?\DateTimeImmutable, at: \DateTimeImmutable, email_changed: bool}> */
    public array $changes = [];
    /** PV-391: the stored contacts no longer open. */
    public bool $unreadable = false;

    public function domain(string $id, string $accountId, string $name, string $registrar = 'domainnameapi', bool $simulated = true, ?DomainContact $invoice = null): void
    {
        $this->domains[$id] = ['account' => $accountId, 'name' => $name, 'registrar' => $registrar, 'simulated' => $simulated, 'invoice' => $invoice, 'held' => false, 'left' => false];
    }

    public function state(string $accountId, string $domainId): ?DomainContactState
    {
        $d = $this->domains[$domainId] ?? null;
        if ($d === null || $d['account'] !== $accountId || $d['left']) {
            return null;
        }
        $newest = null;
        $current = null;
        foreach ($this->changes as $id => $c) {
            if ($c['domain'] !== $domainId) {
                continue;
            }
            $newest = new ContactChangeView($id, $c['state'], $c['code'], $c['at']);
            if ($c['state'] === JobState::Succeeded) {
                $current = $c['contact'];
            }
        }

        return new DomainContactState($domainId, $d['name'], $d['registrar'], $d['simulated'], $current ?? $d['invoice'], $current === null, $newest, $d['held']);
    }

    public function add(NewContactChange $change, int $limit, int $windowSeconds): ContactChangeRequestResult
    {
        $state = $this->state($change->accountId, $change->domainId);
        if ($state === null) {
            return new ContactChangeRequestResult(ContactChangeRequestResult::NOT_FOUND);
        }
        if ($state->onHold) {
            return new ContactChangeRequestResult(ContactChangeRequestResult::SUSPENDED);
        }
        if (DomainContacts::isNg($state->name) || !in_array(DomainContacts::key($state->registrar, $state->simulated), $change->available, true)) {
            return new ContactChangeRequestResult(ContactChangeRequestResult::UNAVAILABLE);
        }
        if ($state->change?->isOpen() ?? false) {
            return new ContactChangeRequestResult(ContactChangeRequestResult::PENDING);
        }
        if ($change->contact->same($state->contact)) {
            return new ContactChangeRequestResult(ContactChangeRequestResult::UNCHANGED);
        }
        $since = $change->now->modify('-' . $windowSeconds . ' seconds');
        $recent = array_filter($this->changes, static fn (array $c): bool => $c['domain'] === $change->domainId && $c['at'] > $since);
        if (count($recent) >= $limit) {
            $oldest = PHP_INT_MAX;
            foreach ($recent as $c) {
                $oldest = min($oldest, $c['at']->getTimestamp());
            }

            return new ContactChangeRequestResult(ContactChangeRequestResult::TOO_MANY, null, max(1, $oldest + $windowSeconds - $change->now->getTimestamp()));
        }
        $id = bin2hex(random_bytes(16));
        $emailChanged = $change->contact->emailDiffers($state->contact);
        $this->changes[$id] = [
            'domain' => $change->domainId, 'account' => $change->accountId, 'contact' => $change->contact, 'state' => JobState::Queued,
            'code' => null, 'attempts' => 0, 'next' => $change->now, 'token' => null, 'until' => null, 'at' => $change->now, 'email_changed' => $emailChanged,
        ];

        return new ContactChangeRequestResult(ContactChangeRequestResult::ADDED, $id, 0, $emailChanged);
    }

    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array
    {
        return [];
    }

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedContactChange
    {
        foreach ($this->changes as $id => $c) {
            if (!in_array($c['state'], [JobState::Queued, JobState::RetryWait], true) || $c['next'] === null || $c['next'] > $now) {
                continue;
            }
            $token = bin2hex(random_bytes(16));
            $this->changes[$id] = ['state' => JobState::Running, 'attempts' => $c['attempts'] + 1, 'token' => $token, 'until' => $now->modify('+' . $leaseSeconds . ' seconds'), 'next' => null] + $c;
            $d = $this->domains[$c['domain']];

            return new ClaimedContactChange($id, $c['domain'], $c['account'], 'c1000000000000000000000000000001', $d['name'], $d['registrar'], $d['simulated'], $this->unreadable ? null : $c['contact'], $c['attempts'] + 1, $token);
        }

        return null;
    }

    public function finish(ClaimedContactChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool
    {
        $c = $this->changes[$change->id] ?? null;
        if ($c === null || $c['state'] !== JobState::Running || $c['token'] !== $change->leaseToken) {
            return false;
        }
        $this->changes[$change->id] = ['state' => $state, 'code' => $code, 'next' => $nextAttemptAt, 'token' => null, 'until' => null] + $c;

        return true;
    }
}
