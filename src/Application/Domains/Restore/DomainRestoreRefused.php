<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Restore;

/** Why a restore request was not taken (THREAT-MODEL-PROVISIONING.md PV-229, PV-230). Codes only. */
final class DomainRestoreRefused extends \RuntimeException
{
    public const string MALFORMED = 'malformed_request';
    public const string NOT_FOUND = 'domain_not_found';
    public const string NOT_OFFERED = 'restore_not_offered';
    public const string TOO_MANY = 'too_many_requests';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct($reason);
    }
}
