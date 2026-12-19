<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

use PaxofiCloud\Domain\Provisioning\JobOutcome;

/** Whether a domain we hold is being transferred away (PV-281). */
final readonly class TransferOutStatus
{
    public const string NONE = 'none';
    public const string PENDING = 'pending';
    public const string GONE = 'gone';
    public const string PROBLEM = 'problem';

    private function __construct(public string $state, public ?JobOutcome $problem = null)
    {
    }

    public static function none(): self
    {
        return new self(self::NONE);
    }

    public static function pending(): self
    {
        return new self(self::PENDING);
    }

    public static function gone(): self
    {
        return new self(self::GONE);
    }

    public static function problem(JobOutcome $outcome): self
    {
        return new self(self::PROBLEM, $outcome);
    }
}
