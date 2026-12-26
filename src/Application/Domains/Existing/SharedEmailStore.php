<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** The staff's list of addresses that prove nothing (THREAT-MODEL-EXISTING-DOMAINS.md ED-9). */
interface SharedEmailStore
{
    /** @return list<array{address: string, added_at: \DateTimeImmutable}> */
    public function all(): array;

    /** False when it is on the list already. */
    public function add(string $address, string $staffId, \DateTimeImmutable $at): bool;

    /** False when it is not on the list. */
    public function remove(string $address): bool;
}
