<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use PaxofiCloud\Application\Domains\Restore\DomainRestoreRequestStore;

/**
 * Restore requests in MySQL (THREAT-MODEL-PROVISIONING.md PV-230). A plain
 * INSERT (no UPDATE privilege); the unique key on domain and expiry makes a
 * second request for the same term a no-op, and only a duplicate on that key
 * counts as one.
 */
final readonly class MysqlDomainRestoreRequestStore implements DomainRestoreRequestStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(private Connection $connection)
    {
    }

    public function add(string $id, string $domainId, string $accountId, string $actorId, \DateTimeImmutable $expiresAt, \DateTimeImmutable $requestedAt): bool
    {
        try {
            $this->connection->execute(
                'INSERT INTO domain_restore_requests (id, domain_id, account_id, actor_id, expires_at, requested_at)
                 VALUES (:id, :domain, :account, :actor, :expires, :at)',
                [
                    'id' => $id,
                    'domain' => $domainId,
                    'account' => $accountId,
                    'actor' => $actorId,
                    'expires' => self::utc($expiresAt),
                    'at' => self::utc($requestedAt),
                ],
            );
        } catch (\RuntimeException $e) {
            if (self::duplicate($e)) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    private static function duplicate(\RuntimeException $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_domain_restore_requests_term')) {
                return true;
            }
        }

        return false;
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
