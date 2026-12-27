<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\FoundHostingAccount;
use PaxofiCloud\Domain\Hosting\HostingServer;

/**
 * Deleting an account on a hosting server, and the readings that go before it
 * (THREAT-MODEL-HOSTING.md HO-86 to HO-89). Apart from HostingAccounts on
 * purpose: it has its own token, which only the deletion run opens. Every
 * method throws HostingServerUnreadable with a fixed reason.
 */
interface HostingRemovals
{
    public function simulated(): bool;

    /**
     * WHM `listaccts`: null only when the server clearly says it has no such account.
     *
     * @phpstan-impure
     */
    public function find(HostingServer $server, string $userName): ?FoundHostingAccount;

    /**
     * WHM `backup_set_list_combined`: the day of the newest backup of each
     * account that is kept on another machine. Accounts without one are left out.
     *
     * @return array<string, \DateTimeImmutable> by user name
     */
    public function backups(HostingServer $server): array;

    /** WHM `removeacct`. Returning says only that the call ended; find() decides whether it worked. */
    public function remove(HostingServer $server, string $userName): void;
}
