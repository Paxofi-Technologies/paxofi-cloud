<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Outside;

/** Why a request about a domain registered elsewhere was refused (THREAT-MODEL-PROVISIONING.md §4.51). A fixed code. */
final class OutsideDomainRefused extends \RuntimeException
{
    public const string INVALID = 'invalid_domain';
    public const string SUBDOMAIN = 'outside_subdomain';
    public const string NOT_ALLOWED = 'domain_not_allowed';
    public const string CLOSED = 'outside_dns_closed';
    public const string NOT_FOUND = 'domain_not_found';
    public const string EXISTS = OutsideDomainStore::EXISTS;
    public const string FULL = OutsideDomainStore::FULL;
    public const string OWN = OutsideDomainStore::OWN;
    public const string SUSPENDED = OutsideDomain::SUSPENDED;
    public const string TOO_MANY = 'too_many_requests';
    /** Staff only (PV-411). */
    public const string MALFORMED = 'validation_failed';
    public const string STEP_UP = 'step_up_failed';
    public const string NOT_CHANGED = 'outside_not_changed';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Outside domain request refused: ' . $reason);
    }
}
