<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Provisioning;

use PaxofiCloud\Application\Domains\Dns\Cleanup\DnsZoneCleanup;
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
        // ED-16: a domain without an order stands for itself, by name.
        $rows = $this->repository->fetchAll('SELECT number FROM orders WHERE id = :id UNION ALL SELECT name FROM domains WHERE id = :domain AND order_id IS NULL', ['id' => $orderId, 'domain' => $orderId]);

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
        // PV-308: domains whose registrar has not answered a read for three days; counted only.
        $unread = $this->repository->fetchAll(
            'SELECT COUNT(*) AS unread FROM domain_registry_reads g
             WHERE g.unknown_since <= UTC_TIMESTAMP(6) - INTERVAL 3 DAY
               AND NOT EXISTS (SELECT 1 FROM domain_transfers_out tx WHERE tx.domain_id = g.domain_id AND tx.left_at IS NOT NULL)',
        );
        // PV-354: counted only.
        $flagged = $this->repository->fetchAll('SELECT COUNT(*) AS flagged FROM dns_record_flags');
        $stale = $this->repository->fetchAll(
            'SELECT COUNT(*) AS stale FROM dns_zone_departures WHERE done_at IS NULL AND left_at <= UTC_TIMESTAMP(6) - INTERVAL '
            . (DnsZoneCleanup::DEADLINE_DAYS + 1) . ' DAY',
        );

        return new WaitingJobs(
            Row::int($row, 'waiting'),
            Row::int($row, 'uncertain'),
            is_string($oldest) ? new \DateTimeImmutable($oldest, new \DateTimeZone('UTC')) : null,
            Row::int($held[0] ?? ['held' => 0], 'held'),
            Row::int($unread[0] ?? ['unread' => 0], 'unread'),
            Row::int($flagged[0] ?? ['flagged' => 0], 'flagged'),
            Row::int($stale[0] ?? ['stale' => 0], 'stale'),
        );
    }
}
