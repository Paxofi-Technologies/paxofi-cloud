<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity;

/** An account's owner and the address they sign in with now. */
final readonly class AccountOwner
{
    public function __construct(public string $identityId, public string $email)
    {
    }
}
