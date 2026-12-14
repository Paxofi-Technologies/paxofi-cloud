<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Domain\Identity\CustomerRole;

/** The caller's role in an account, read fresh on every call (§6.33, T-68). */
interface AccountRoles
{
    /** Null when the identity is not a member of the account, or its stored role is unknown. */
    public function roleOf(string $accountId, string $identityId): ?CustomerRole;
}
