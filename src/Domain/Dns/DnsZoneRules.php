<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Dns;

/**
 * Rules that look at the whole zone, not one record (domain management
 * threat model DM-14): the same record twice is refused, and a CNAME never
 * shares its name with any other record, another CNAME included.
 */
final class DnsZoneRules
{
    public const string DUPLICATE = 'dns_record_duplicate';
    public const string CNAME_CONFLICT = 'dns_cname_conflict';

    /**
     * Why the candidate cannot join the zone, or null when it can.
     *
     * @param iterable<DnsRecord> $others the zone's records, without the one the candidate replaces
     */
    public static function refusal(iterable $others, DnsRecord $candidate): ?string
    {
        foreach ($others as $other) {
            if ($other->sameRecord($candidate)) {
                return self::DUPLICATE;
            }
            if ($other->name === $candidate->name && ($other->type === RecordType::CNAME || $candidate->type === RecordType::CNAME)) {
                return self::CNAME_CONFLICT;
            }
        }

        return null;
    }

    private function __construct()
    {
    }
}
