<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

/** What happened when an order with undelivered lines was looked at (PV-38). */
enum CompensationOutcome: string
{
    case Requested = 'requested';
    case NothingLeft = 'nothing_left';
    case NeedsStaff = 'needs_staff';
}
