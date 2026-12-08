<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\Setup;

/** The operator reset was refused: no active member has that address (§6.30). */
final class StaffSignInResetRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Staff sign-in reset refused: ' . $reason);
    }
}
