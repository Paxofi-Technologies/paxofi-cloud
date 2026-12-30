<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\HostingSalesStore;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL "Hosting sales" setting and test customers (migration 0097; THREAT-MODEL-HOSTING.md HO-93, HO-94). */
final readonly class MysqlHostingSalesStore implements HostingSalesStore
{
    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function level(OperatingSwitch $switch = OperatingSwitch::HostingSales): ?string
    {
        $row = $this->repository->fetchAll("SELECT order_level FROM operating_switches WHERE switch_key = :switch AND scope = ''", ['switch' => $switch->value])[0] ?? null;

        return $row === null ? null : Row::string($row, 'order_level');
    }

    public function isTestCustomer(string $accountId): bool
    {
        return $this->repository->fetchAll('SELECT 1 AS listed FROM hosting_test_customers WHERE account_id = :account', ['account' => $accountId]) !== [];
    }

    public function testCustomers(): array
    {
        return array_map(static fn (array $row): array => [
            'account_id' => Row::string($row, 'account_id'),
            'email' => is_string($row['email'] ?? null) ? $row['email'] : null,
            'added_at' => new \DateTimeImmutable(Row::string($row, 'added_at'), new \DateTimeZone('UTC')),
        ], $this->repository->fetchAll(
            "SELECT t.account_id, t.added_at,
                    (SELECT i.email FROM account_members m JOIN identities i ON i.id = m.identity_id
                      WHERE m.account_id = t.account_id AND m.role = 'owner' AND i.status = 'active' ORDER BY m.created_at, m.identity_id LIMIT 1) AS email
             FROM hosting_test_customers t ORDER BY t.added_at, t.account_id",
            [],
        ));
    }

    public function accountOwnedBy(string $emailLookup): ?string
    {
        $rows = $this->repository->fetchAll(
            "SELECT m.account_id FROM identities i JOIN account_members m ON m.identity_id = i.id AND m.role = 'owner'
             WHERE i.email_lookup = :lookup AND i.status = 'active' LIMIT 2",
            ['lookup' => $emailLookup],
        );

        return count($rows) === 1 ? Row::string($rows[0], 'account_id') : null;
    }

    public function add(string $accountId, string $staffId, \DateTimeImmutable $at): bool
    {
        return $this->connection->execute(
            'INSERT IGNORE INTO hosting_test_customers (account_id, added_by, added_at) VALUES (:account, :staff, :at)',
            ['account' => $accountId, 'staff' => $staffId, 'at' => $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')],
        ) === 1;
    }

    public function remove(string $accountId): bool
    {
        return $this->connection->execute('DELETE FROM hosting_test_customers WHERE account_id = :account', ['account' => $accountId]) === 1;
    }
}
