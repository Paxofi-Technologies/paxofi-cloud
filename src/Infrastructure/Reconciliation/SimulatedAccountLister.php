<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Reconciliation;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Reconciliation\HostingAccountLister;
use PaxofiCloud\Application\Reconciliation\ListedHostingAccount;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Infrastructure\Persistence\Row;
use PaxofiCloud\Integration\Hosting\Simulated\SimulatedHostingServers;

/** The accounts of the staging server (THREAT-MODEL-HOSTING.md HO-6). */
final readonly class SimulatedAccountLister implements HostingAccountLister
{
    public function __construct(private Repository $repository, string $appEnv)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('The simulated hosting server is never used in production.');
        }
    }

    public function accounts(HostingServer $server): array
    {
        if (str_starts_with($server->hostName, SimulatedHostingServers::DOWN)) {
            throw new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
        }

        return array_map(
            static fn (array $row): ListedHostingAccount => new ListedHostingAccount(Row::string($row, 'user_name'), Row::string($row, 'domain'), ($row['suspend_reason'] ?? null) !== null),
            $this->repository->fetchAll('SELECT user_name, domain, suspend_reason FROM hosting_simulated_accounts WHERE server_id = :server', ['server' => $server->id]),
        );
    }
}
