<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Notifications;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\CustomerNoticeStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Customer notices on MySQL (THREAT-MODEL-NOTIFICATIONS.md). add() runs in the caller's transaction, like the email it belongs to. */
final readonly class MysqlCustomerNoticeStore implements CustomerNoticeStore
{
    private const string TIME = 'Y-m-d H:i:s.u';
    private const int MOST = 100;

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function add(string $emailLookup, string $area, string $title, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            "INSERT INTO customer_notices (id, identity_id, area, title, created_at)
             SELECT :id, i.id, :area, :title, :now FROM identities i WHERE i.email_lookup = :lookup AND i.status = 'active'",
            ['id' => bin2hex(random_bytes(16)), 'area' => $area, 'title' => $title, 'now' => self::time($now), 'lookup' => $emailLookup],
        );
    }

    public function recent(string $identityId, \DateTimeImmutable $since, int $limit): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT id, area, title, created_at, read_at IS NOT NULL AS is_read FROM customer_notices
             WHERE identity_id = :identity AND created_at >= :since ORDER BY created_at DESC, id DESC LIMIT ' . self::MOST,
            ['identity' => $identityId, 'since' => self::time($since)],
        );

        return array_map(static fn (array $row): array => [
            'id' => Row::string($row, 'id'),
            'area' => Row::string($row, 'area'),
            'title' => Row::string($row, 'title'),
            'created_at' => new \DateTimeImmutable(Row::string($row, 'created_at'), new \DateTimeZone('UTC')),
            'read' => Row::int($row, 'is_read') === 1,
        ], array_slice($rows, 0, max(1, $limit)));
    }

    public function unread(string $identityId, \DateTimeImmutable $since): int
    {
        $rows = $this->repository->fetchAll(
            'SELECT COUNT(*) AS n FROM customer_notices WHERE identity_id = :identity AND created_at >= :since AND read_at IS NULL',
            ['identity' => $identityId, 'since' => self::time($since)],
        );

        return Row::int($rows[0] ?? ['n' => 0], 'n');
    }

    public function read(string $identityId, string $id, bool $older, \DateTimeImmutable $now): bool
    {
        $rows = $this->repository->fetchAll('SELECT created_at FROM customer_notices WHERE id = :id AND identity_id = :identity', ['id' => $id, 'identity' => $identityId]);
        if ($rows === []) {
            return false;
        }
        if ($older) {
            $this->connection->execute(
                'UPDATE customer_notices SET read_at = :now WHERE identity_id = :identity AND created_at <= :until AND read_at IS NULL',
                ['now' => self::time($now), 'identity' => $identityId, 'until' => Row::string($rows[0], 'created_at')],
            );
        } else {
            $this->connection->execute(
                'UPDATE customer_notices SET read_at = :now WHERE id = :id AND identity_id = :identity AND read_at IS NULL',
                ['now' => self::time($now), 'id' => $id, 'identity' => $identityId],
            );
        }

        return true;
    }

    private static function time(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }
}
