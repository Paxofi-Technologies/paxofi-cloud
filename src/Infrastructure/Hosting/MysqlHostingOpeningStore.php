<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\HostingOpeningStore;
use PaxofiCloud\Application\Hosting\HostingOpening;
use PaxofiCloud\Domain\Hosting\HostingApp;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL requests to open cPanel (migration 0076; THREAT-MODEL-HOSTING.md HO-16). */
final readonly class MysqlHostingOpeningStore implements HostingOpeningStore
{
    private const string COLUMNS = 'SELECT id, service_id, account_id, identity_id, app, public_key, requested_at, answered_at, code, sealed_link FROM hosting_open_requests';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function add(HostingOpening $opening): void
    {
        $this->connection->execute(
            'INSERT INTO hosting_open_requests (id, service_id, account_id, identity_id, app, public_key, requested_at) VALUES (:id, :service, :account, :identity, :app, :key, :at)',
            [
                'id' => $opening->id, 'service' => $opening->serviceId, 'account' => $opening->accountId, 'identity' => $opening->identityId,
                'app' => $opening->app->value, 'key' => $opening->publicKey, 'at' => self::utc($opening->requestedAt),
            ],
        );
    }

    public function due(\DateTimeImmutable $since, int $limit): array
    {
        return array_map(self::map(...), $this->repository->fetchAll(
            self::COLUMNS . ' WHERE answered_at IS NULL AND requested_at > :since ORDER BY requested_at, id LIMIT ' . max(1, min(50, $limit)),
            ['since' => self::utc($since)],
        ));
    }

    public function answer(string $id, string $code, #[\SensitiveParameter] ?string $sealedLink, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'UPDATE hosting_open_requests SET answered_at = :at, code = :code, sealed_link = :link WHERE id = :id AND answered_at IS NULL',
            ['at' => self::utc($at), 'code' => $code, 'link' => $sealedLink, 'id' => $id],
        );
    }

    public function find(string $identityId, string $accountId, string $id): ?HostingOpening
    {
        $row = $this->repository->fetchAll(
            self::COLUMNS . ' WHERE id = :id AND identity_id = :identity AND account_id = :account',
            ['id' => $id, 'identity' => $identityId, 'account' => $accountId],
        )[0] ?? null;

        return $row === null ? null : self::map($row);
    }

    public function delete(string $id): bool
    {
        return $this->connection->execute('DELETE FROM hosting_open_requests WHERE id = :id', ['id' => $id]) === 1;
    }

    public function purge(\DateTimeImmutable $before): void
    {
        $this->connection->execute('DELETE FROM hosting_open_requests WHERE requested_at < :before', ['before' => self::utc($before)]);
    }

    /** @param array<string, mixed> $row */
    private static function map(array $row): HostingOpening
    {
        return new HostingOpening(
            Row::string($row, 'id'),
            Row::string($row, 'service_id'),
            Row::string($row, 'account_id'),
            Row::string($row, 'identity_id'),
            HostingApp::from(Row::string($row, 'app')),
            Row::string($row, 'public_key'),
            new \DateTimeImmutable(Row::string($row, 'requested_at'), new \DateTimeZone('UTC')),
            is_string($row['answered_at'] ?? null) ? new \DateTimeImmutable($row['answered_at'], new \DateTimeZone('UTC')) : null,
            is_string($row['code'] ?? null) ? $row['code'] : null,
            is_string($row['sealed_link'] ?? null) ? $row['sealed_link'] : null,
        );
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
