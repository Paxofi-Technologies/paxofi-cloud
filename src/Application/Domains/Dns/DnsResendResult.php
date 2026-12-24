<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

/** What the store did with a staff "Send again" (PV-363). */
final readonly class DnsResendResult
{
    public const string QUEUED = 'queued';
    public const string NOT_FOUND = 'dns_change_not_found';
    /** Only a change that needs staff can be sent again. */
    public const string NOT_WAITING = 'dns_change_not_waiting';
    public const string SUPERSEDED = 'dns_change_superseded';
    /** Expired, left us, or its DNS is not live. */
    public const string UNAVAILABLE = 'dns_unavailable';
    public const string SUSPENDED = 'domain_suspended';

    public function __construct(public string $result, public ?string $accountId = null, public ?string $domainId = null)
    {
    }
}
