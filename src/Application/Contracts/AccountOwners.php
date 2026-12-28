<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Identity\AccountOwner;

/** Who to tell about a security change in an account (THREAT-MODEL-PROVISIONING.md PV-387). */
interface AccountOwners
{
    /** The oldest active owner of the account; null when it has none. */
    public function ownerOf(string $accountId): ?AccountOwner;
}
