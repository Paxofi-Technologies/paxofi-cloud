<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\Setup;

/** A sign-in reset that was refused, with a fixed reason (§6.30, §6.36). */
final class StaffSignInResetRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Staff sign-in reset refused: ' . $reason);
    }
}
