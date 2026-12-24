<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Monitoring;

/**
 * How one real call to a monitored service ended (SS-2), from the HTTP
 * status alone. `answered` means the service is up and refused that one
 * request (a 4xx other than 401, 403 or 429). `old_data` is only for our own
 * DNS servers and their backup (SS-15).
 */
enum CallOutcome: string
{
    case Ok = 'ok';
    case Answered = 'answered';
    case AuthRefused = 'auth_refused';
    case RateLimited = 'rate_limited';
    case ServerError = 'server_error';
    case NoResponse = 'no_response';
    case OldData = 'old_data';

    public static function fromHttpStatus(int $status): self
    {
        return match (true) {
            $status === 401, $status === 403 => self::AuthRefused,
            $status === 429 => self::RateLimited,
            $status >= 500 => self::ServerError,
            $status >= 400 => self::Answered,
            default => self::Ok,
        };
    }

    /** The service answered normally. */
    public function isSuccess(): bool
    {
        return $this === self::Ok || $this === self::Answered;
    }

    /** Counts towards "down": nothing usable or up to date came back. */
    public function isOutage(): bool
    {
        return $this === self::ServerError || $this === self::NoResponse || $this === self::OldData;
    }
}
