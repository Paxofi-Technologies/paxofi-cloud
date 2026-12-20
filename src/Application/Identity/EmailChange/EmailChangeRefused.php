<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity\EmailChange;

/** Why an email change, confirmation or undo was refused (threat model §6.34). The reason is a stable API code. */
final class EmailChangeRefused extends \RuntimeException
{
    public const string INVALID = 'validation_failed';
    public const string THROTTLED = 'too_many_attempts';
    public const string COOLDOWN = 'email_change_cooldown';
    public const string LINK_INVALID = 'email_change_link_invalid';
    public const string UNAVAILABLE = 'email_unavailable';
    public const string ACCOUNT_UNAVAILABLE = 'account_unavailable';

    /** @param array<string, string> $errors field => error code, for INVALID only */
    public function __construct(public readonly string $reason, public readonly array $errors = [], public readonly int $retryAfterSeconds = 0)
    {
        parent::__construct('Email change refused: ' . $reason . '.');
    }

    /** @param array<string, string> $errors */
    public static function invalid(array $errors): self
    {
        return new self(self::INVALID, $errors);
    }

    public static function throttled(int $retryAfterSeconds): self
    {
        return new self(self::THROTTLED, retryAfterSeconds: max(1, $retryAfterSeconds));
    }
}
