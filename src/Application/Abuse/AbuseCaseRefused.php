<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Abuse;

/** Why something staff asked about a report was refused. */
final class AbuseCaseRefused extends \RuntimeException
{
    public const string INVALID = 'validation_failed';
    public const string NOT_FOUND = 'report_not_found';
    public const string ALREADY_CLOSED = 'report_closed';
    public const string TOO_MANY = 'too_many_requests';

    /** @param array<string, string> $errors */
    public function __construct(public readonly string $reason, public readonly array $errors = [], public readonly int $retryAfter = 0)
    {
        parent::__construct('Abuse case refused: ' . $reason);
    }

    public function status(): int
    {
        return match ($this->reason) {
            self::INVALID => 422,
            self::NOT_FOUND => 404,
            self::TOO_MANY => 429,
            default => 409,
        };
    }
}
