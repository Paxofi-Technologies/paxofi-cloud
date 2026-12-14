<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\AccountRoles;
use PaxofiCloud\Domain\Identity\CustomerRole;

final class InMemoryAccountRoles implements AccountRoles
{
    /** @var array<string, CustomerRole> "account|identity" => role */
    public array $roles = [];
    public int $reads = 0;

    public function set(string $accountId, string $identityId, ?CustomerRole $role): void
    {
        if ($role === null) {
            unset($this->roles[$accountId . '|' . $identityId]);

            return;
        }
        $this->roles[$accountId . '|' . $identityId] = $role;
    }

    public function roleOf(string $accountId, string $identityId): ?CustomerRole
    {
        $this->reads++;

        return $this->roles[$accountId . '|' . $identityId] ?? null;
    }
}
