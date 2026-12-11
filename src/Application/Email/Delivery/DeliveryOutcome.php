<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email\Delivery;

/**
 * What a provider reported about one sent message (email threat model E-15).
 * A closed list: provider free text never reaches the database (E-10, M-21).
 */
enum DeliveryOutcome: string
{
    case Delivered = 'delivered';
    case Deferred = 'deferred';
    case SoftBounce = 'soft_bounce';
    case HardBounce = 'hard_bounce';
    case Complaint = 'complaint';
    case Blocked = 'blocked';
    case Failed = 'failed';
}
