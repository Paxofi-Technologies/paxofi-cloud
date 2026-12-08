<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Orders;

/** A staff member asked for orders faster than the screen allows (PT-33). */
final class AdminOrdersThrottled extends \RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('throttled');
    }
}
