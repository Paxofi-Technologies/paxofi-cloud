<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingRemovals;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Hosting\FoundHostingAccount;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Deletes from the simulated server only (THREAT-MODEL-HOSTING.md HO-92). A
 * domain starting with simulate-keeps is still there after the call,
 * simulate-nobackup has no backup, and simulate-lost is deleted but the
 * answer is lost.
 */
final readonly class SimulatedHostingRemovals implements HostingRemovals
{
    public const string KEEPS = 'simulate-keeps';
    public const string NO_BACKUP = 'simulate-nobackup';

    public function __construct(private SimulatedHostingAccounts $accounts, private Connection $connection, private Repository $repository, private Clock $clock)
    {
    }

    public function simulated(): bool
    {
        return true;
    }

    public function find(HostingServer $server, string $userName): ?FoundHostingAccount
    {
        return $this->accounts->find($server, $userName);
    }

    public function backups(HostingServer $server): array
    {
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $backups = [];
        foreach ($this->repository->fetchAll('SELECT user_name, domain FROM hosting_simulated_accounts WHERE server_id = :server', ['server' => $server->id]) as $row) {
            if (!str_starts_with(Row::string($row, 'domain'), self::NO_BACKUP)) {
                $backups[Row::string($row, 'user_name')] = $today;
            }
        }

        return $backups;
    }

    public function remove(HostingServer $server, string $userName): void
    {
        $account = $this->find($server, $userName) ?? throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        if (str_starts_with($account->domain, self::KEEPS)) {
            return;
        }
        $this->connection->execute('DELETE FROM hosting_simulated_accounts WHERE server_id = :server AND user_name = :user', ['server' => $server->id, 'user' => $userName]);
        if (str_starts_with($account->domain, SimulatedHostingAccounts::LOST)) {
            throw new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
        }
    }
}
