<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Identity;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\AccountOwners;
use PaxofiCloud\Application\Identity\AccountOwner;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** PV-387: the same owner as for transfers out (PV-279), read when needed. */
final readonly class MysqlAccountOwners implements AccountOwners
{
    public function __construct(private Repository $repository)
    {
    }

    public function ownerOf(string $accountId): ?AccountOwner
    {
        $row = $this->repository->fetchAll(
            "SELECT i.id, i.email FROM account_members m JOIN identities i ON i.id = m.identity_id
             WHERE m.account_id = :account AND m.role = 'owner' AND i.status = 'active' ORDER BY m.created_at, m.identity_id LIMIT 1",
            ['account' => $accountId],
        )[0] ?? null;

        return $row === null ? null : new AccountOwner(Row::string($row, 'id'), Row::string($row, 'email'));
    }
}
