<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** Why cPanel was not opened: a fixed code (THREAT-MODEL-HOSTING.md HO-16). */
final class HostingOpenRefused extends \RuntimeException
{
    public const string MALFORMED = 'malformed_request';
    public const string NOT_FOUND = 'service_not_found';
    public const string NOT_ACTIVE = 'service_not_active';
    public const string TOO_MANY = 'too_many_attempts';

    /** @param self::* $reason */
    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Hosting not opened: ' . $reason);
    }
}
