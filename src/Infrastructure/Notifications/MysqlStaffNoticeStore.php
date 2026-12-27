<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Notifications;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\StaffNoticeStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Staff notices on MySQL (THREAT-MODEL-NOTIFICATIONS.md NB-9). add() runs in the caller's transaction, like the email it belongs to. */
final readonly class MysqlStaffNoticeStore implements StaffNoticeStore
{
    private const string TIME = 'Y-m-d H:i:s.u';
    /** The kinds are bound as one comma-separated value; template names hold no comma. */
    private const string MINE = 'staff_id = :staff AND FIND_IN_SET(kind, :kinds) > 0';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function add(string $emailLookup, string $kind, string $title, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            "INSERT INTO staff_notices (id, staff_id, kind, title, created_at)
             SELECT :id, s.id, :kind, :title, :now FROM staff_members s WHERE s.email_lookup = :lookup AND s.status = 'active'",
            ['id' => bin2hex(random_bytes(16)), 'kind' => $kind, 'title' => $title, 'now' => self::time($now), 'lookup' => $emailLookup],
        );
    }

    public function recent(string $staffId, array $kinds, \DateTimeImmutable $since): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT id, kind, title, created_at, read_at IS NOT NULL AS is_read FROM staff_notices
             WHERE ' . self::MINE . ' AND created_at >= :since ORDER BY created_at DESC, id DESC LIMIT 100',
            ['staff' => $staffId, 'kinds' => implode(',', $kinds), 'since' => self::time($since)],
        );

        return array_map(static fn (array $row): array => [
            'id' => Row::string($row, 'id'),
            'kind' => Row::string($row, 'kind'),
            'title' => Row::string($row, 'title'),
            'created_at' => new \DateTimeImmutable(Row::string($row, 'created_at'), new \DateTimeZone('UTC')),
            'read' => Row::int($row, 'is_read') === 1,
        ], $rows);
    }

    public function unread(string $staffId, array $kinds, \DateTimeImmutable $since): int
    {
        $rows = $this->repository->fetchAll(
            'SELECT COUNT(*) AS n FROM staff_notices WHERE ' . self::MINE . ' AND created_at >= :since AND read_at IS NULL',
            ['staff' => $staffId, 'kinds' => implode(',', $kinds), 'since' => self::time($since)],
        );

        return Row::int($rows[0] ?? ['n' => 0], 'n');
    }

    public function read(string $staffId, array $kinds, string $id, bool $older, \DateTimeImmutable $now): bool
    {
        $mine = ['staff' => $staffId, 'kinds' => implode(',', $kinds)];
        $rows = $this->repository->fetchAll('SELECT created_at FROM staff_notices WHERE id = :id AND ' . self::MINE, ['id' => $id] + $mine);
        if ($rows === []) {
            return false;
        }
        if ($older) {
            $this->connection->execute(
                'UPDATE staff_notices SET read_at = :now WHERE ' . self::MINE . ' AND created_at <= :until AND read_at IS NULL',
                ['now' => self::time($now), 'until' => Row::string($rows[0], 'created_at')] + $mine,
            );
        } else {
            $this->connection->execute(
                'UPDATE staff_notices SET read_at = :now WHERE id = :id AND staff_id = :staff AND read_at IS NULL',
                ['now' => self::time($now), 'id' => $id, 'staff' => $staffId],
            );
        }

        return true;
    }

    private static function time(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }
}
