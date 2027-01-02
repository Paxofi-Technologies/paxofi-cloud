<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\DuplicateHostingServer;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL pool of hosting servers (migration 0074; THREAT-MODEL-HOSTING.md HO-2). */
final readonly class MysqlHostingServerStore implements HostingServerStore
{
    private const string COLUMNS = 'SELECT id, name, host_name, state, max_accounts, max_disk_percent, disk_gb, read_at, accounts, disk_percent, tried_at, last_code FROM hosting_servers';

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function all(): array
    {
        $packages = [];
        foreach ($this->repository->fetchAll('SELECT server_id, package FROM hosting_server_packages ORDER BY server_id, package') as $row) {
            $packages[Row::string($row, 'server_id')][] = Row::string($row, 'package');
        }

        return array_map(
            static fn (array $row): HostingServer => self::server($row, $packages[Row::string($row, 'id')] ?? []),
            $this->repository->fetchAll(self::COLUMNS . ' ORDER BY name'),
        );
    }

    public function find(string $id): ?HostingServer
    {
        foreach ($this->all() as $server) {
            if ($server->id === $id) {
                return $server;
            }
        }

        return null;
    }

    public function add(HostingServer $server, string $by, \DateTimeImmutable $at): void
    {
        $this->unique(fn () => $this->connection->execute(
            'INSERT INTO hosting_servers (id, name, host_name, state, max_accounts, max_disk_percent, disk_gb, created_at, updated_at, updated_by)
             VALUES (:id, :name, :host, :state, :accounts, :disk, :disk_gb, :created, :updated, :by)',
            [
                'id' => $server->id, 'name' => $server->name, 'host' => $server->hostName, 'state' => $server->state->value,
                'accounts' => $server->maxAccounts, 'disk' => $server->maxDiskPercent, 'disk_gb' => $server->diskGb, 'created' => self::utc($at), 'updated' => self::utc($at), 'by' => $by,
            ],
        ));
    }

    public function change(string $id, string $name, int $maxAccounts, int $maxDiskPercent, int $diskGb, string $by, \DateTimeImmutable $at): void
    {
        $this->unique(fn () => $this->connection->execute(
            'UPDATE hosting_servers SET name = :name, max_accounts = :accounts, max_disk_percent = :disk, disk_gb = :disk_gb, updated_at = :at, updated_by = :by WHERE id = :id',
            ['id' => $id, 'name' => $name, 'accounts' => $maxAccounts, 'disk' => $maxDiskPercent, 'disk_gb' => $diskGb, 'at' => self::utc($at), 'by' => $by],
        ));
    }

    public function move(string $id, ServerState $from, ServerState $to, string $by, \DateTimeImmutable $at): bool
    {
        return $this->connection->execute(
            'UPDATE hosting_servers SET state = :to, updated_at = :at, updated_by = :by WHERE id = :id AND state = :from',
            ['id' => $id, 'to' => $to->value, 'from' => $from->value, 'at' => self::utc($at), 'by' => $by],
        ) === 1;
    }

    public function recordReading(string $id, ServerReading $reading, \DateTimeImmutable $at): void
    {
        $this->transactions->transaction(function () use ($id, $reading, $at): void {
            $this->connection->execute(
                'UPDATE hosting_servers SET read_at = :read, accounts = :accounts, disk_percent = :disk, tried_at = :tried, last_code = NULL WHERE id = :id',
                ['id' => $id, 'read' => self::utc($at), 'accounts' => $reading->accounts, 'disk' => $reading->diskPercent, 'tried' => self::utc($at)],
            );
            $this->connection->execute('DELETE FROM hosting_server_packages WHERE server_id = :id', ['id' => $id]);
            foreach (array_unique($reading->packages) as $package) {
                $this->connection->execute('INSERT INTO hosting_server_packages (server_id, package) VALUES (:id, :package)', ['id' => $id, 'package' => $package]);
            }
        });
    }

    public function recordFailure(string $id, string $code, \DateTimeImmutable $at): void
    {
        $this->connection->execute('UPDATE hosting_servers SET tried_at = :at, last_code = :code WHERE id = :id', ['id' => $id, 'at' => self::utc($at), 'code' => $code]);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $packages
     */
    private static function server(array $row, array $packages): HostingServer
    {
        return new HostingServer(
            Row::string($row, 'id'),
            Row::string($row, 'name'),
            Row::string($row, 'host_name'),
            ServerState::from(Row::string($row, 'state')),
            Row::int($row, 'max_accounts'),
            Row::int($row, 'max_disk_percent'),
            $row['read_at'] === null ? null : new ServerReading(Row::int($row, 'accounts'), Row::int($row, 'disk_percent'), $packages),
            self::time($row['read_at'] === null ? null : Row::string($row, 'read_at')),
            self::time($row['tried_at'] === null ? null : Row::string($row, 'tried_at')),
            $row['last_code'] === null ? null : Row::string($row, 'last_code'),
            $row['disk_gb'] === null ? null : Row::int($row, 'disk_gb'),
        );
    }

    /** @param \Closure(): int $write */
    private function unique(\Closure $write): void
    {
        try {
            $write();
        } catch (\RuntimeException $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062) {
                    throw new DuplicateHostingServer('A hosting server already has that name or host name.', 0, $e);
                }
            }
            throw $e;
        }
    }

    private static function time(?string $value): ?\DateTimeImmutable
    {
        return $value === null ? null : new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
