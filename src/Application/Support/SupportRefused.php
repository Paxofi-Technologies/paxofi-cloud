<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Support;

/** Why a support request was refused: a fixed code, and the fields that are wrong. */
final class SupportRefused extends \RuntimeException
{
    public const string INVALID = 'validation_failed';
    public const string NOT_FOUND = 'ticket_not_found';
    public const string TOO_MANY_OPEN = 'too_many_open_tickets';
    public const string FULL = 'ticket_full';
    public const string TOO_MANY = 'too_many_requests';
    /** Staff only. */
    public const string REPLY_NOT_FOUND = 'saved_reply_not_found';
    public const string TITLE_TAKEN = 'title_taken';

    /** @param array<string, string> $errors */
    public function __construct(public readonly string $reason, public readonly array $errors = [], public readonly int $retryAfter = 0)
    {
        parent::__construct('Support request refused: ' . $reason);
    }

    public function status(): int
    {
        return match ($this->reason) {
            self::INVALID => 422,
            self::NOT_FOUND, self::REPLY_NOT_FOUND => 404,
            self::TOO_MANY => 429,
            default => 409,
        };
    }
}
