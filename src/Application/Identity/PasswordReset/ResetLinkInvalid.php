<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity\PasswordReset;

/** Unknown, malformed, used and expired reset links are deliberately indistinguishable (T-25). */
final class ResetLinkInvalid extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('This reset link has already been used or has expired.');
    }
}
