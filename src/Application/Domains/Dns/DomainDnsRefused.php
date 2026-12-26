<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

/** Why a DNS request was refused (domain management threat model DM-2, DM-14 to DM-16). A fixed code, and field codes for an invalid record. */
final class DomainDnsRefused extends \RuntimeException
{
    public const string MALFORMED = 'malformed_request';
    public const string INVALID = 'validation_failed';
    public const string NOT_FOUND = DnsEditResult::NOT_FOUND;
    public const string RECORD_NOT_FOUND = DnsEditResult::RECORD_NOT_FOUND;
    public const string UNAVAILABLE = DnsEditResult::UNAVAILABLE;
    public const string UNCHANGED = DnsEditResult::UNCHANGED;
    public const string DUPLICATE = DnsEditResult::DUPLICATE;
    public const string CNAME_CONFLICT = DnsEditResult::CNAME_CONFLICT;
    public const string ZONE_FULL = DnsEditResult::ZONE_FULL;
    public const string TOO_MANY = DnsEditResult::TOO_MANY;
    public const string PLAN_CHANGED = DnsEditResult::PLAN_CHANGED;
    public const string CONFIRM_REMOVAL = DnsEditResult::CONFIRM_REMOVAL;
    public const string SPF_MULTIPLE = EmailSetupPlan::SPF_MULTIPLE;
    public const string SPF_TOO_MANY = EmailSetupPlan::SPF_TOO_MANY;

    /** THREAT-MODEL-HOSTING.md HO-38: no active hosting of this account for the domain, or its server was not read yet. */
    public const string NOT_HOSTED = 'hosting_not_ready';

    /** @param array<string, string> $errors field => code, for INVALID */
    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0, public readonly array $errors = [])
    {
        parent::__construct('DNS request refused: ' . $reason);
    }
}
