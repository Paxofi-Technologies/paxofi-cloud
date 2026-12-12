<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity\PasswordReset;

final class PasswordResetThrottled extends \RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct('Too many password reset attempts.');
    }
}
