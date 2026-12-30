<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Reconciliation;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Reconciliation\OurHosting;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Hosting services of one server for the nightly comparison (THREAT-MODEL-RECONCILIATION.md RC-7). Reads only. */
final readonly class MysqlOurHosting implements OurHosting
{
    public function __construct(private Repository $repository)
    {
    }

    public function onServer(string $serverId, \DateTimeImmutable $quietSince): array
    {
        $since = $quietSince->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $services = [];
        foreach ($this->repository->fetchAll(
            "SELECT user_name, domain, IF(removed_at IS NOT NULL, 'removed', state) AS state,
                    state <> 'creating' AND sync_at IS NULL AND state_changed_at < :since AND COALESCE(removed_at < :since2, 1) AS settled
             FROM hosting_services WHERE server_id = :server",
            ['since' => $since, 'since2' => $since, 'server' => $serverId],
        ) as $row) {
            $services[Row::string($row, 'user_name')] = ['domain' => Row::string($row, 'domain'), 'state' => Row::string($row, 'state'), 'settled' => Row::int($row, 'settled') === 1];
        }

        return $services;
    }
}
