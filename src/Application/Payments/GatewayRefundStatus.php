<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

/** Where the gateway says a refund is (PY-28). Anything that is not final is Pending. */
enum GatewayRefundStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
}
