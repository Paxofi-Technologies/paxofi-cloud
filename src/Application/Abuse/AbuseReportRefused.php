<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Abuse;

/** Why a report from the public form was refused: a fixed code, and the fields that are wrong. */
final class AbuseReportRefused extends \RuntimeException
{
    public const string INVALID = 'validation_failed';
    public const string CLOSED = 'abuse_form_closed';
    public const string TOO_MANY = 'too_many_requests';

    /** @param array<string, string> $errors */
    public function __construct(public readonly string $reason, public readonly array $errors = [], public readonly int $retryAfter = 0)
    {
        parent::__construct('Abuse report refused: ' . $reason);
    }

    public function status(): int
    {
        return match ($this->reason) {
            self::INVALID => 422,
            self::TOO_MANY => 429,
            default => 409,
        };
    }
}
