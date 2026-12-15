<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

/** The calls that change what our DNS servers hold. Every one passes DnsWriteGuard first. */
enum DnsWriteAction: string
{
    case CreateZone = 'create_zone';
    case ReplaceRecordSet = 'replace_record_set';
    case DeleteZone = 'delete_zone';
}
