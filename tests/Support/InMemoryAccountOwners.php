<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\AccountOwners;
use PaxofiCloud\Application\Identity\AccountOwner;

final class InMemoryAccountOwners implements AccountOwners
{
    /** @var array<string, AccountOwner> account => owner */
    public array $owners = [];

    public function ownerOf(string $accountId): ?AccountOwner
    {
        return $this->owners[$accountId] ?? null;
    }
}
