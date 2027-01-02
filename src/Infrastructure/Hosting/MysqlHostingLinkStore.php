<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\HostingLinkStore;
use PaxofiCloud\Application\Hosting\HostingLink;
use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Hosting\HostedSite;
use PaxofiCloud\Domain\Hosting\SiteDns;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL side of connecting a domain to the hosting bought with it (migration 0109; THREAT-MODEL-HOSTING.md HO-99 to HO-101). */
final readonly class MysqlHostingLinkStore implements HostingLinkStore
{
    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function due(\DateTimeImmutable $now, bool $simulated, int $limit): array
    {
        // HO-99: the domain was registered by this same order, for this account, as the hosting's own name.
        $rows = $this->repository->fetchAll(
            "SELECT s.id, s.account_id, s.order_id, s.line_no, s.activated_at, d.id AS domain_id, r.address, r.mail_sender, r.mail_key, r.dns, r.dns_checked_at,
                l.connected_at, l.sender_done, l.key_done, l.told_at
             FROM hosting_services s
             JOIN order_line_hosting h ON h.order_id = s.order_id AND h.line_no = s.line_no AND h.domain_source = 'cart'
             JOIN domains d ON d.order_id = s.order_id AND d.account_id = s.account_id AND d.name = s.domain
             JOIN hosting_service_readings r ON r.service_id = s.id AND r.address IS NOT NULL
             LEFT JOIN hosting_domain_links l ON l.service_id = s.id
             WHERE s.state = 'active' AND s.simulated = :simulated AND (l.service_id IS NULL OR (l.finished_at IS NULL AND l.next_at <= :now))
             ORDER BY l.next_at, s.activated_at, s.id LIMIT " . max(1, $limit),
            ['simulated' => $simulated ? 1 : 0, 'now' => self::utc($now)],
        );

        return array_map(static function (array $row) use ($now): HostingLink {
            $connected = self::time($row, 'connected_at');
            $checked = self::time($row, 'dns_checked_at');
            $sender = $row['mail_sender'] ?? null;
            $key = $row['mail_key'] ?? null;

            return new HostingLink(
                Row::string($row, 'id'),
                Row::string($row, 'account_id'),
                Row::string($row, 'order_id'),
                Row::int($row, 'line_no'),
                Row::string($row, 'domain_id'),
                self::time($row, 'activated_at') ?? $now,
                new HostedSite(Row::string($row, 'address'), is_string($sender) ? new HostedMail($sender, is_string($key) ? $key : null) : null),
                $connected !== null && $checked !== null && $checked >= $connected && ($row['dns'] ?? null) === SiteDns::Here->value,
                $connected,
                $connected !== null && Row::int($row, 'sender_done') === 1,
                $connected !== null && Row::int($row, 'key_done') === 1,
                ($row['told_at'] ?? null) !== null,
            );
        }, $rows);
    }

    public function later(string $serviceId, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'INSERT INTO hosting_domain_links (service_id, next_at) VALUES (:service, :at) AS new ON DUPLICATE KEY UPDATE next_at = new.next_at',
            ['service' => $serviceId, 'at' => self::utc($at)],
        );
    }

    public function connected(string $serviceId, bool $sender, bool $key, \DateTimeImmutable $now, \DateTimeImmutable $nextAt): void
    {
        $this->connection->execute(
            'INSERT INTO hosting_domain_links (service_id, next_at, connected_at, sender_done, key_done) VALUES (:service, :next, :now, :sender, :key) AS new
             ON DUPLICATE KEY UPDATE next_at = new.next_at, connected_at = COALESCE(hosting_domain_links.connected_at, new.connected_at), sender_done = new.sender_done, key_done = new.key_done',
            ['service' => $serviceId, 'next' => self::utc($nextAt), 'now' => self::utc($now), 'sender' => $sender ? 1 : 0, 'key' => $key ? 1 : 0],
        );
    }

    public function tell(string $serviceId, \DateTimeImmutable $now): bool
    {
        return $this->connection->execute(
            'UPDATE hosting_domain_links SET told_at = :now WHERE service_id = :service AND connected_at IS NOT NULL AND told_at IS NULL',
            ['now' => self::utc($now), 'service' => $serviceId],
        ) === 1;
    }

    public function finish(string $serviceId, string $result, \DateTimeImmutable $now): void
    {
        $at = self::utc($now);
        $this->connection->execute(
            'INSERT INTO hosting_domain_links (service_id, next_at, finished_at, result) VALUES (:service, :next, :now, :result) AS new
             ON DUPLICATE KEY UPDATE finished_at = new.finished_at, result = new.result',
            ['service' => $serviceId, 'next' => $at, 'now' => $at, 'result' => $result],
        );
    }

    /** @param array<string, mixed> $row */
    private static function time(array $row, string $key): ?\DateTimeImmutable
    {
        return is_string($row[$key] ?? null) ? new \DateTimeImmutable($row[$key], new \DateTimeZone('UTC')) : null;
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
