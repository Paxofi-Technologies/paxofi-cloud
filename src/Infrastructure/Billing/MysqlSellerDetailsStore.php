<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Billing;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\SellerDetailsStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Seller details in MySQL: one row, id 1 (migration 0037, PD-4, PD-10). */
final readonly class MysqlSellerDetailsStore implements SellerDetailsStore
{
    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function current(): ?array
    {
        $row = $this->repository->fetchAll(
            'SELECT legal_name, address, rc_number, tin, vat_number, email, updated_at FROM seller_details WHERE id = 1',
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        $optional = static fn (string $key): string => is_string($row[$key] ?? null) ? $row[$key] : '';

        return [
            'name' => Row::string($row, 'legal_name'),
            'address' => Row::string($row, 'address'),
            'rc' => $optional('rc_number'),
            'tin' => Row::string($row, 'tin'),
            'vat' => $optional('vat_number'),
            'email' => $optional('email'),
            'updated_at' => new \DateTimeImmutable(Row::string($row, 'updated_at') . ' UTC'),
        ];
    }

    public function save(array $settings, string $staffId, \DateTimeImmutable $now): void
    {
        $nullable = static fn (string $v): ?string => $v === '' ? null : $v;
        $this->connection->execute(
            'INSERT INTO seller_details (id, legal_name, address, rc_number, tin, vat_number, email, updated_by, updated_at)
             VALUES (1, :name, :address, :rc, :tin, :vat, :email, :staff, :at)
             ON DUPLICATE KEY UPDATE legal_name = VALUES(legal_name), address = VALUES(address), rc_number = VALUES(rc_number),
                 tin = VALUES(tin), vat_number = VALUES(vat_number), email = VALUES(email),
                 updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
            [
                'name' => $settings['name'],
                'address' => $settings['address'],
                'rc' => $nullable($settings['rc']),
                'tin' => $settings['tin'],
                'vat' => $nullable($settings['vat']),
                'email' => $nullable($settings['email']),
                'staff' => $staffId,
                'at' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            ],
        );
    }
}
