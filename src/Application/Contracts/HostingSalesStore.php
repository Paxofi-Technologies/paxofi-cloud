<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;

/** The "Hosting sales" setting and its test customers (THREAT-MODEL-HOSTING.md HO-93, HO-94). */
interface HostingSalesStore
{
    /** The stored setting of a switch open to test customers; null when it was never set. */
    public function level(OperatingSwitch $switch = OperatingSwitch::HostingSales): ?string;

    public function isTestCustomer(string $accountId): bool;

    /** @return list<array{account_id: string, email: ?string, added_at: \DateTimeImmutable}> oldest first; the email of the account's active owner */
    public function testCustomers(): array;

    /** The one account this confirmed, active customer owns; null when there is none, or more than one. */
    public function accountOwnedBy(string $emailLookup): ?string;

    /** False when it is on the list already. */
    public function add(string $accountId, string $staffId, \DateTimeImmutable $at): bool;

    /** False when it is not on the list. */
    public function remove(string $accountId): bool;
}
