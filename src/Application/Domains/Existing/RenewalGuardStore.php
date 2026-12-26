<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** The registrars' own renewals (THREAT-MODEL-EXISTING-DOMAINS.md ED-23 to ED-28). */
interface RenewalGuardStore
{
    /**
     * A domain that renews by itself at its registrar and is with a customer, or that staff asked to turn off.
     *
     * @param list<string> $registrars
     * @return array{id: string, registrar: string, name: string, asked_by: ?string}|null
     */
    public function due(array $registrars, \DateTimeImmutable $now): ?array;

    public function turnedOff(string $id): void;

    public function notTurnedOff(string $id, string $code, \DateTimeImmutable $again): void;

    /** ED-26. False when it does not renew by itself, is gone, or was asked for already. */
    public function ask(string $id, string $staffId, \DateTimeImmutable $now): bool;

    /**
     * ED-27: decides what was seen long enough ago.
     *
     * @return list<array{id: string, registrar: string, name: string, expires_before: \DateTimeImmutable, expires_at: \DateTimeImmutable}> newly unpaid
     */
    public function decide(\DateTimeImmutable $now): array;

    /** False when it is not open. */
    public function closeUnpaid(string $id, string $staffId, \DateTimeImmutable $now): bool;

    public function recordCheck(string $registrar, string $staffId, \DateTimeImmutable $now): void;

    /** @return array<string, array{on: int, off: int, unknown: int, checked_at: ?\DateTimeImmutable}> by registrar */
    public function summary(): array;

    /** @return list<array{id: string, registrar: string, name: string, expires_at: ?\DateTimeImmutable, with_customer: bool, turning_off: bool, code: ?string}> */
    public function renewing(int $limit): array;

    /** @return list<array{id: string, registrar: string, name: string, expires_before: \DateTimeImmutable, expires_at: \DateTimeImmutable, with_customer: bool}> */
    public function unpaid(int $limit): array;
}
