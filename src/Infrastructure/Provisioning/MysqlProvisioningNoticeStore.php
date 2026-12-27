<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Provisioning;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\ProvisioningNoticeStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Reads for the customer's "it is ready" emails (E-19); constant SQL, no writes. */
final readonly class MysqlProvisioningNoticeStore implements ProvisioningNoticeStore
{
    private const string OWNER = "LEFT JOIN account_members m ON m.account_id = s.account_id AND m.role = 'owner'
        LEFT JOIN identities o ON o.id = m.identity_id AND o.status = 'active'
        WHERE s.order_id = :order_id AND s.line_no = :line_no";
    private const string FIRST = ' ORDER BY o.id IS NULL, m.created_at, o.id LIMIT 1';

    public function __construct(private Repository $repository)
    {
    }

    public function domain(string $orderId, int $lineNo): ?array
    {
        $row = $this->repository->fetchAll(
            'SELECT s.name AS domain, s.expires_at AS until_at, o.email, o.full_name FROM domains s ' . self::OWNER . self::FIRST,
            ['order_id' => $orderId, 'line_no' => $lineNo],
        )[0] ?? null;

        return $row === null ? null : ['domain' => Row::string($row, 'domain'), 'until' => self::until($row)] + self::owner($row);
    }

    public function hosting(string $orderId, int $lineNo): ?array
    {
        $row = $this->repository->fetchAll(
            'SELECT s.domain, s.plan_name, s.paid_until AS until_at, o.email, o.full_name FROM hosting_services s ' . self::OWNER . " AND s.state = 'active'" . self::FIRST,
            ['order_id' => $orderId, 'line_no' => $lineNo],
        )[0] ?? null;

        return $row === null ? null : ['domain' => Row::string($row, 'domain'), 'plan' => Row::string($row, 'plan_name'), 'until' => self::until($row)] + self::owner($row);
    }

    /** @param array<string, mixed> $row */
    private static function until(array $row): \DateTimeImmutable
    {
        return new \DateTimeImmutable(Row::string($row, 'until_at'), new \DateTimeZone('UTC'));
    }

    /**
     * @param array<string, mixed> $row
     * @return array{owner_email: ?string, owner_name: string}
     */
    private static function owner(array $row): array
    {
        $email = $row['email'] ?? null;
        $name = $row['full_name'] ?? null;

        return ['owner_email' => is_string($email) && $email !== '' ? $email : null, 'owner_name' => is_string($name) ? $name : ''];
    }
}
