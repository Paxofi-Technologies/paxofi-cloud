<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** Why a change on the Existing domains page was refused: a fixed code. */
final class ExistingDomainRefused extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string NOT_FOUND = 'not_found';
    public const string THROTTLED = 'too_many_attempts';

    /** @param self::* $reason */
    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Existing domains: ' . $reason);
    }
}
