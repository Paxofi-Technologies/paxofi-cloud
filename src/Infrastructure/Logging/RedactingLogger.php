<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Logging;

use Paxofi\Core\Contracts\Logger;

/**
 * Takes secrets and personal data out of every log line, by field name and by
 * shape (THREAT-MODEL-IDENTITY T-40). Callers already leave them out; this is
 * for what nobody meant to log, such as the message of an unexpected error.
 */
final readonly class RedactingLogger implements Logger
{
    private const string GONE = '[redacted]';
    private const int MAX_DEPTH = 8;

    /** Fields whose value is never written. `code` is not one: it is a reason in our logs. */
    private const string FIELDS = '/^(?:.*_)?(?:password|passwd|secret|secrets|token|cookie|authorization|csrf|totp|otp|recovery_codes?|auth_code|transfer_code|api_?key|private_key|credentials?|session_id)$/i';

    /** @var array<string, string> pattern => what is written instead */
    private const array SHAPES = [
        // The user and password of a URL.
        '/(?<=:\/\/)[^\s\/@:]+:[^\s\/@]+(?=@)/' => self::GONE,
        '/[A-Za-z0-9._%+\'-]{1,64}@[A-Za-z0-9-]{1,63}(?:\.[A-Za-z0-9-]{1,63}){1,8}/' => '[email]',
        '/\bBearer +[A-Za-z0-9._~+\/=:-]{8,}/i' => self::GONE,
        '/\bBasic +[A-Za-z0-9+\/]{16,}={0,2}/' => self::GONE,
        '/\b[sp]k_(?:live|test)_[A-Za-z0-9]{8,}/' => self::GONE,
        '/\bFLW(?:SECK|PUBK)[A-Za-z0-9_-]{8,}/' => self::GONE,
        '/\botpauth:\/\/[^\s"]+/i' => self::GONE,
        // Our own session IDs, CSRF tokens and one-time links: 43 characters of base64url with a capital, a small letter and a digit.
        '/(?<![A-Za-z0-9_-])(?=[A-Za-z_-]*[0-9])(?=[a-z0-9_-]*[A-Z])(?=[A-Z0-9_-]*[a-z])[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/' => self::GONE,
    ];

    public function __construct(private Logger $inner)
    {
    }

    public function debug(string $message, array $context = []): void
    {
        $this->inner->debug(self::text($message), self::context($context));
    }

    public function info(string $message, array $context = []): void
    {
        $this->inner->info(self::text($message), self::context($context));
    }

    public function warning(string $message, array $context = []): void
    {
        $this->inner->warning(self::text($message), self::context($context));
    }

    public function error(string $message, array $context = []): void
    {
        $this->inner->error(self::text($message), self::context($context));
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private static function context(array $context): array
    {
        $clean = [];
        foreach (self::fields($context) as $key => $value) {
            $clean[(string) $key] = $value;
        }

        return $clean;
    }

    /**
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    private static function fields(array $context, int $depth = 0): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            $key = (string) $key;
            $clean[self::text($key)] = match (true) {
                $value === null, is_bool($value) => $value,
                preg_match(self::FIELDS, $key) === 1 => self::GONE,
                is_string($value) => self::text($value),
                is_array($value) => $depth < self::MAX_DEPTH ? self::fields($value, $depth + 1) : self::GONE,
                default => $value,
            };
        }

        return $clean;
    }

    private static function text(string $text): string
    {
        // A byte that is not UTF-8 would make the line, and the error it reports, disappear.
        $text = mb_scrub($text, 'UTF-8');

        return preg_replace(array_keys(self::SHAPES), array_values(self::SHAPES), $text) ?? self::GONE;
    }
}
