<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Domain\Dns\DnsZoneRules;

/** What the store did with an edit, checked under the domain's order lock (DM-2, DM-14 to DM-16). */
final readonly class DnsEditResult
{
    public const string APPLIED = 'applied';
    public const string NOT_FOUND = 'domain_not_found';
    public const string RECORD_NOT_FOUND = 'dns_record_not_found';
    public const string UNAVAILABLE = 'dns_unavailable';
    public const string UNCHANGED = 'dns_record_unchanged';
    public const string DUPLICATE = DnsZoneRules::DUPLICATE;
    public const string CNAME_CONFLICT = DnsZoneRules::CNAME_CONFLICT;
    public const string ZONE_FULL = 'dns_zone_full';
    public const string TOO_MANY = 'too_many_requests';
    /** PV-368: the zone changed after the customer saw the email set-up plan. */
    public const string PLAN_CHANGED = 'dns_email_plan_changed';
    /** PV-369: the plan removes records and the customer has not agreed. */
    public const string CONFIRM_REMOVAL = 'dns_email_confirm_removal';

    /** @param list<string> $changeIds the change requests queued, one per record set touched */
    public function __construct(
        public string $result,
        public ?string $recordId = null,
        public array $changeIds = [],
        public int $retryAfter = 0,
        public ?EmailSetupPlan $emailPlan = null,
    ) {
    }
}
