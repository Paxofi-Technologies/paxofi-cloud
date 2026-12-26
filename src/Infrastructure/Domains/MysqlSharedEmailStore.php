<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Domains\Existing\SharedEmailStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** migration 0079; THREAT-MODEL-EXISTING-DOMAINS.md ED-9. */
final readonly class MysqlSharedEmailStore implements SharedEmailStore
{
    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function all(): array
    {
        return array_map(static fn (array $row): array => [
            'address' => Row::string($row, 'address'),
            'added_at' => new \DateTimeImmutable(Row::string($row, 'added_at'), new \DateTimeZone('UTC')),
        ], $this->repository->fetchAll('SELECT address, added_at FROM domain_shared_emails ORDER BY address', []));
    }

    public function add(string $address, string $staffId, \DateTimeImmutable $at): bool
    {
        return $this->connection->execute(
            'INSERT IGNORE INTO domain_shared_emails (address, added_by, added_at) VALUES (:address, :staff, :at)',
            ['address' => $address, 'staff' => $staffId, 'at' => $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')],
        ) === 1;
    }

    public function remove(string $address): bool
    {
        return $this->connection->execute('DELETE FROM domain_shared_emails WHERE address = :address', ['address' => $address]) === 1;
    }
}
