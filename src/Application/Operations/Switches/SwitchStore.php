<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

/**
 * Storage for operating switches (OS-10). The "ForUpdate" reads lock their
 * rows and must run inside a transaction.
 *
 * Switch row: {switch, scope, on, level, changed_at, changed_by}.
 * Change row: {id, switch, scope, action, level, reason, requested_by, requested_at, expires_at, state, decided_by, decided_at}.
 */
interface SwitchStore
{
    /** @return list<array{switch: string, scope: string}> the on/off switches that are on */
    public function onSwitches(): array;

    /** @return list<array{switch: string, scope: string, on: bool, level: ?string, changed_at: \DateTimeImmutable, changed_by: string}> */
    public function states(): array;

    /** @return list<array{id: string, switch: string, scope: string, action: string, level: ?string, reason: string, requested_by: string, requested_at: \DateTimeImmutable, expires_at: ?\DateTimeImmutable, state: string, decided_by: ?string, decided_at: ?\DateTimeImmutable}> newest first */
    public function changes(int $limit): array;

    /** Locks the switch row (creating it, off, if missing) and returns whether it is on. */
    public function lockSwitch(string $switch, string $scope, \DateTimeImmutable $now): bool;

    /** @return array{id: string, switch: string, scope: string, action: string, level: ?string, reason: string, requested_by: string, requested_at: \DateTimeImmutable, expires_at: ?\DateTimeImmutable, state: string, decided_by: ?string, decided_at: ?\DateTimeImmutable}|null */
    public function changeForUpdate(string $id): ?array;

    /** @return list<string> ids of open turn-on requests for the switch */
    public function openRequests(string $switch, string $scope): array;

    public function addChange(string $id, string $switch, string $scope, string $action, string $reason, string $requestedBy, \DateTimeImmutable $at, ?\DateTimeImmutable $expiresAt, string $state, ?string $level = null): void;

    public function decide(string $id, string $state, string $by, \DateTimeImmutable $at): void;

    /** @return list<array{scope: string, level: string}> the "New domain orders" settings (OS-14) */
    public function orderLevels(): array;

    /** Locks the row of a switch with settings (creating it, Off, if missing) and returns its setting. */
    public function lockLevel(string $switch, string $scope, \DateTimeImmutable $now): string;

    public function setLevel(string $switch, string $scope, string $level, string $by, \DateTimeImmutable $at, string $changeId): void;

    public function setSwitch(string $switch, string $scope, bool $on, string $by, \DateTimeImmutable $at, string $changeId): void;
}
