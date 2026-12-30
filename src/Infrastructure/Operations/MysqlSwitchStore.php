<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Operations;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Operations\Switches\SwitchStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL storage for operating switches (migrations 0064, 0073 and 0097; THREAT-MODEL-OPERATING-SWITCHES.md OS-10). */
final readonly class MysqlSwitchStore implements SwitchStore
{
    private const string TIME = 'Y-m-d H:i:s.u';
    private const string CHANGE_COLUMNS = 'id, switch_key, scope, action, order_level, reason, requested_by, requested_at, expires_at, state, decided_by, decided_at';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function onSwitches(): array
    {
        return array_map(
            static fn (array $row): array => ['switch' => Row::string($row, 'switch_key'), 'scope' => Row::string($row, 'scope')],
            $this->repository->fetchAll('SELECT switch_key, scope FROM operating_switches WHERE is_on = 1 AND order_level IS NULL'),
        );
    }

    public function states(): array
    {
        return array_map(static fn (array $row): array => [
            'switch' => Row::string($row, 'switch_key'),
            'scope' => Row::string($row, 'scope'),
            'on' => Row::int($row, 'is_on') === 1,
            'level' => is_string($row['order_level'] ?? null) ? $row['order_level'] : null,
            'changed_at' => self::at(Row::string($row, 'changed_at')),
            'changed_by' => Row::string($row, 'changed_by'),
        ], $this->repository->fetchAll('SELECT switch_key, scope, is_on, order_level, changed_at, changed_by FROM operating_switches'));
    }

    public function changes(int $limit): array
    {
        return array_map(
            self::change(...),
            $this->repository->fetchAll('SELECT ' . self::CHANGE_COLUMNS . ' FROM operating_switch_changes ORDER BY requested_at DESC, id DESC LIMIT ' . max(1, min(200, $limit))),
        );
    }

    public function lockSwitch(string $switch, string $scope, \DateTimeImmutable $now): bool
    {
        $rows = $this->repository->fetchAll(
            'SELECT is_on FROM operating_switches WHERE switch_key = :switch AND scope = :scope FOR UPDATE',
            ['switch' => $switch, 'scope' => $scope],
        );
        if ($rows !== []) {
            return Row::int($rows[0], 'is_on') === 1;
        }
        // OS-5: a switch never set before is off; its row is created so it can be locked.
        $this->connection->execute(
            'INSERT IGNORE INTO operating_switches (switch_key, scope, is_on, changed_at, changed_by, change_id) VALUES (:switch, :scope, 0, :at, \'system\', NULL)',
            ['switch' => $switch, 'scope' => $scope, 'at' => self::time($now)],
        );
        $rows = $this->repository->fetchAll(
            'SELECT is_on FROM operating_switches WHERE switch_key = :switch AND scope = :scope FOR UPDATE',
            ['switch' => $switch, 'scope' => $scope],
        );

        return $rows !== [] && Row::int($rows[0], 'is_on') === 1;
    }

    public function changeForUpdate(string $id): ?array
    {
        $rows = $this->repository->fetchAll('SELECT ' . self::CHANGE_COLUMNS . ' FROM operating_switch_changes WHERE id = :id FOR UPDATE', ['id' => $id]);

        return $rows === [] ? null : self::change($rows[0]);
    }

    public function openRequests(string $switch, string $scope): array
    {
        return array_map(
            static fn (array $row): string => Row::string($row, 'id'),
            $this->repository->fetchAll(
                'SELECT id FROM operating_switch_changes WHERE switch_key = :switch AND scope = :scope AND action = \'turn_on\' AND state = \'open\' FOR UPDATE',
                ['switch' => $switch, 'scope' => $scope],
            ),
        );
    }

    public function addChange(string $id, string $switch, string $scope, string $action, string $reason, string $requestedBy, \DateTimeImmutable $at, ?\DateTimeImmutable $expiresAt, string $state, ?string $level = null): void
    {
        $this->connection->execute(
            'INSERT INTO operating_switch_changes (id, switch_key, scope, action, order_level, reason, requested_by, requested_at, expires_at, state, decided_by, decided_at)
             VALUES (:id, :switch, :scope, :action, :level, :reason, :by, :at, :expires, :state, :decided_by, :decided_at)',
            [
                'id' => $id,
                'switch' => $switch,
                'scope' => $scope,
                'action' => $action,
                'level' => $level,
                'reason' => $reason,
                'by' => $requestedBy,
                'at' => self::time($at),
                'expires' => $expiresAt === null ? null : self::time($expiresAt),
                'state' => $state,
                // A turn-off is decided by the person who made it, at once.
                'decided_by' => $state === 'done' ? $requestedBy : null,
                'decided_at' => $state === 'done' ? self::time($at) : null,
            ],
        );
    }

    public function decide(string $id, string $state, string $by, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'UPDATE operating_switch_changes SET state = :state, decided_by = :by, decided_at = :at WHERE id = :id AND state = \'open\'',
            ['state' => $state, 'by' => $by, 'at' => self::time($at), 'id' => $id],
        );
    }

    public function orderLevels(): array
    {
        return array_map(
            static fn (array $row): array => ['scope' => Row::string($row, 'scope'), 'level' => Row::string($row, 'order_level')],
            $this->repository->fetchAll('SELECT scope, order_level FROM operating_switches WHERE switch_key = \'new_orders\''),
        );
    }

    public function lockLevel(string $switch, string $scope, \DateTimeImmutable $now): string
    {
        $select = 'SELECT order_level FROM operating_switches WHERE switch_key = :switch AND scope = :scope FOR UPDATE';
        $rows = $this->repository->fetchAll($select, ['switch' => $switch, 'scope' => $scope]);
        if ($rows === []) {
            // OS-18, OS-25: a setting never made is Off; its row is created so it can be locked.
            $this->connection->execute(
                'INSERT IGNORE INTO operating_switches (switch_key, scope, is_on, order_level, changed_at, changed_by, change_id) VALUES (:switch, :scope, 0, \'off\', :at, \'system\', NULL)',
                ['switch' => $switch, 'scope' => $scope, 'at' => self::time($now)],
            );
            $rows = $this->repository->fetchAll($select, ['switch' => $switch, 'scope' => $scope]);
        }

        return $rows === [] ? 'off' : Row::string($rows[0], 'order_level');
    }

    public function setLevel(string $switch, string $scope, string $level, string $by, \DateTimeImmutable $at, string $changeId): void
    {
        $this->connection->execute(
            'UPDATE operating_switches SET is_on = :on, order_level = :level, changed_at = :at, changed_by = :by, change_id = :change WHERE switch_key = :switch AND scope = :scope',
            ['on' => $level === 'on' ? 1 : 0, 'level' => $level, 'at' => self::time($at), 'by' => $by, 'change' => $changeId, 'switch' => $switch, 'scope' => $scope],
        );
    }

    public function setSwitch(string $switch, string $scope, bool $on, string $by, \DateTimeImmutable $at, string $changeId): void
    {
        $this->connection->execute(
            'UPDATE operating_switches SET is_on = :on, changed_at = :at, changed_by = :by, change_id = :change WHERE switch_key = :switch AND scope = :scope',
            ['on' => $on ? 1 : 0, 'at' => self::time($at), 'by' => $by, 'change' => $changeId, 'switch' => $switch, 'scope' => $scope],
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, switch: string, scope: string, action: string, level: ?string, reason: string, requested_by: string, requested_at: \DateTimeImmutable, expires_at: ?\DateTimeImmutable, state: string, decided_by: ?string, decided_at: ?\DateTimeImmutable}
     */
    private static function change(array $row): array
    {
        $expires = $row['expires_at'] ?? null;
        $decidedBy = $row['decided_by'] ?? null;
        $decidedAt = $row['decided_at'] ?? null;
        $level = $row['order_level'] ?? null;

        return [
            'id' => Row::string($row, 'id'),
            'switch' => Row::string($row, 'switch_key'),
            'scope' => Row::string($row, 'scope'),
            'action' => Row::string($row, 'action'),
            'level' => is_string($level) ? $level : null,
            'reason' => Row::string($row, 'reason'),
            'requested_by' => Row::string($row, 'requested_by'),
            'requested_at' => self::at(Row::string($row, 'requested_at')),
            'expires_at' => is_string($expires) ? self::at($expires) : null,
            'state' => Row::string($row, 'state'),
            'decided_by' => is_string($decidedBy) ? $decidedBy : null,
            'decided_at' => is_string($decidedAt) ? self::at($decidedAt) : null,
        ];
    }

    private static function at(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    private static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }
}
