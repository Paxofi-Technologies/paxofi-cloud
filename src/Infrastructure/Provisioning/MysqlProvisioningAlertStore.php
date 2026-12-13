<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Provisioning;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\ProvisioningAlertStore;
use PaxofiCloud\Application\Provisioning\WaitingJobs;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Reads for staff alerts (PV-43, PV-45, PV-70); constant SQL, no writes. */
final readonly class MysqlProvisioningAlertStore implements ProvisioningAlertStore
{
    public function __construct(private Repository $repository)
    {
    }

    public function orderNumber(string $orderId): ?string
    {
        $rows = $this->repository->fetchAll('SELECT number FROM orders WHERE id = :id', ['id' => $orderId]);

        return $rows === [] ? null : Row::string($rows[0], 'number');
    }

    public function waitingJobs(): WaitingJobs
    {
        $rows = $this->repository->fetchAll(
            "SELECT COUNT(*) AS waiting, COALESCE(SUM(uncertain), 0) AS uncertain, MIN(state_changed_at) AS oldest
             FROM provisioning_jobs WHERE state = 'needs_staff'",
        );
        $row = $rows[0] ?? ['waiting' => 0, 'uncertain' => 0, 'oldest' => null];
        $oldest = $row['oldest'] ?? null;
        // PV-70: held orders are counted, nothing else about them is read.
        $held = $this->repository->fetchAll("SELECT COUNT(*) AS held FROM orders WHERE status = 'fraud_review'");

        return new WaitingJobs(
            Row::int($row, 'waiting'),
            Row::int($row, 'uncertain'),
            is_string($oldest) ? new \DateTimeImmutable($oldest, new \DateTimeZone('UTC')) : null,
            Row::int($held[0] ?? ['held' => 0], 'held'),
        );
    }
}
