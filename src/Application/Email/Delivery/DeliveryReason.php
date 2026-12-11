<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email\Delivery;

/** Optional fixed detail next to an outcome (E-15); never provider text. */
enum DeliveryReason: string
{
    case InvalidAddress = 'invalid_address';
    case Suppressed = 'suppressed';
    case DnsError = 'dns_error';
    case SpamFilter = 'spam_filter';
}
