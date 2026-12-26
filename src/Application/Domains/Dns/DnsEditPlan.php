<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\DnsZoneRules;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Domains\RenewalWindow;

/**
 * What an edit does to a zone, decided from the domain and its records as
 * read under the domain's lock. Every store uses this, so the rules are the
 * same in MySQL and in tests: the domain is one our DNS answers for and not
 * past its grace period (DM-16), the record exists, the zone rules hold
 * (DM-14) and the zone is not full (DM-15). The change rate is the store's
 * to count.
 */
final readonly class DnsEditPlan
{
    /** Real domains wait for our own DNS servers (ADR-003); until then only simulated domains have zones. */
    public const string NOT_LIVE = 'dns_not_live';
    public const string EXPIRED = 'domain_expired';
    /** ED-15: a domain we already held uses other name servers, so our zone would answer for nobody. */
    public const string ELSEWHERE = 'dns_elsewhere';

    /** @param list<array{0: string, 1: RecordType}> $sets the record sets that change, by name and type */
    private function __construct(
        public ?string $refusal,
        public ?ZoneRecord $replaced = null,
        public ?DnsRecord $written = null,
        public array $sets = [],
    ) {
    }

    /** Why this domain's zone cannot be changed now, or null when it can. */
    public static function unavailable(OwnedDomain $domain, \DateTimeImmutable $now): ?string
    {
        if (!$domain->simulated) {
            return self::NOT_LIVE;
        }
        if ($now >= RenewalWindow::graceEnds($domain->expiresAt, $domain->graceDays)) {
            return self::EXPIRED;
        }
        if ($domain->existing && !OurNameServers::anyIn($domain->nameServers ?? [])) {
            return self::ELSEWHERE;
        }

        return null;
    }

    /** Whether the domain's visitors read this zone and it can be changed now: it uses our name servers (THREAT-MODEL-HOSTING.md HO-38). */
    public static function answersFor(OwnedDomain $domain, \DateTimeImmutable $now): bool
    {
        return self::unavailable($domain, $now) === null && ($domain->nameServers === null || OurNameServers::anyIn($domain->nameServers));
    }

    /** @param list<ZoneRecord> $existing every record of the domain's zone */
    public static function decide(OwnedDomain $domain, array $existing, DnsEdit $edit, int $maxRecords): self
    {
        if (self::unavailable($domain, $edit->now) !== null) {
            return new self(DnsEditResult::UNAVAILABLE);
        }
        $replaced = null;
        if ($edit->recordId !== null) {
            foreach ($existing as $record) {
                if ($record->id === $edit->recordId) {
                    $replaced = $record;
                }
            }
            if ($replaced === null) {
                return new self(DnsEditResult::RECORD_NOT_FOUND);
            }
        }
        $written = $edit->record;
        if ($written !== null) {
            if ($replaced !== null && $replaced->record->equals($written)) {
                return new self(DnsEditResult::UNCHANGED);
            }
            $others = [];
            foreach ($existing as $record) {
                if ($record !== $replaced) {
                    $others[] = $record->record;
                }
            }
            $refusal = DnsZoneRules::refusal($others, $written);
            if ($refusal !== null) {
                return new self($refusal);
            }
            if ($edit->kind === DnsEdit::ADD && count($existing) >= $maxRecords) {
                return new self(DnsEditResult::ZONE_FULL);
            }
        }
        $sets = [];
        if ($replaced !== null) {
            $sets[] = [$replaced->record->name, $replaced->record->type];
        }
        if ($written !== null && ($replaced === null || !$replaced->record->sameSet($written))) {
            $sets[] = [$written->name, $written->type];
        }

        return new self(null, $replaced, $written, $sets);
    }
}
