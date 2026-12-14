<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Identity;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\AccountRoles;
use PaxofiCloud\Domain\Identity\CustomerRole;

/** §6.33: `account_members` read on every request; nothing is cached. */
final readonly class MysqlAccountRoles implements AccountRoles
{
    public function __construct(private Repository $repository)
    {
    }

    public function roleOf(string $accountId, string $identityId): ?CustomerRole
    {
        $rows = $this->repository->fetchAll(
            'SELECT role FROM account_members WHERE account_id = :account AND identity_id = :identity',
            ['account' => $accountId, 'identity' => $identityId],
        );
        $role = $rows[0]['role'] ?? null;

        return CustomerRole::fromStored(is_string($role) ? $role : null);
    }
}
