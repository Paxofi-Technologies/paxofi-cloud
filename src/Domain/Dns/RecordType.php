<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Dns;

/**
 * The record types a customer can manage (domain management threat model
 * DM-14). NS and SOA are not here: the zone's own name servers change only
 * through the name server flow (D-4), and the SOA belongs to the DNS servers.
 */
enum RecordType: string
{
    case A = 'A';
    case AAAA = 'AAAA';
    case CNAME = 'CNAME';
    case MX = 'MX';
    case TXT = 'TXT';
    case SRV = 'SRV';
    case CAA = 'CAA';

    /** The fixed lower-case code used in audit details and job rows. */
    public function code(): string
    {
        return strtolower($this->value);
    }
}
