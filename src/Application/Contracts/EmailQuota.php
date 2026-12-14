<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Email\QuotaReading;

/**
 * The provider's remaining send credits (email threat model E-18). Null when
 * they cannot be read: the implementation logs why and never throws.
 */
interface EmailQuota
{
    public function remaining(): ?QuotaReading;
}
