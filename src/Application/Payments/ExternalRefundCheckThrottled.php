<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

/** Too many "Check the gateway for refunds" requests (payments ER-7, PT-70). */
final class ExternalRefundCheckThrottled extends \RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Too many refund check requests.');
    }
}
