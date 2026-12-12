<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Monitoring;

/** Check now was not started (SS-7). */
final class ServiceCheckRefused extends \RuntimeException
{
    public const string RUNNING = 'check_running';
    public const string TOO_SOON = 'too_soon';
    public const string THROTTLED = 'throttled';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct($reason);
    }
}
