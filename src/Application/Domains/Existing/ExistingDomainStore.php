<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** Domains found at the registrars (THREAT-MODEL-EXISTING-DOMAINS.md ED-3, ED-4). */
interface ExistingDomainStore
{
    /** Without a row the registrar was never synced or asked for. */
    public function sync(string $registrar): DomainListSync;

    public function request(string $registrar, \DateTimeImmutable $at): void;

    /**
     * Records a complete list. A domain that is not in it is marked missing,
     * and gone when it was already missing before `$goneBefore`; one that is
     * back is neither. `$sync` is what the list answers: a request left after
     * it stays, and one it answers makes every owner's details due.
     *
     * @return int domains newly gone
     */
    public function saveList(DomainListSync $sync, RegistrarDomainList $list, \DateTimeImmutable $goneBefore, \DateTimeImmutable $at): int;

    public function saveFailure(DomainListSync $sync, string $code, \DateTimeImmutable $at): void;

    /**
     * Domains whose owner is to be read, longest due first. Gone ones and those PaxofiCloud already manages are left out.
     *
     * @param list<string> $registrars
     * @return list<array{id: string, registrar: string, name: string}>
     */
    public function ownersDue(array $registrars, \DateTimeImmutable $now, int $limit): array;

    public function saveOwner(string $id, ?string $hint, \DateTimeImmutable $at, \DateTimeImmutable $dueAgain): void;

    public function ownerFailed(string $id, \DateTimeImmutable $dueAgain): void;

    /** @return array{waiting: int, hidden: int, gone: int, with_email: int, already_here: int} */
    public function counts(): array;

    /**
     * By name; without the domains PaxofiCloud already manages.
     *
     * @param 'waiting'|'hidden'|'gone' $state
     * @return list<array{id: string, registrar: string, name: string, active: bool, expires_at: ?\DateTimeImmutable, owner_hint: ?string, owner_read: bool}>
     */
    public function search(string $state, ?string $registrar, string $text, int $limit): array;

    /** False when there is no such domain or it already is so. */
    public function hide(string $id, bool $hidden, string $staffId, \DateTimeImmutable $at): bool;
}
