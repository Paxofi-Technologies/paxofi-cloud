<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Support;

/** What may be written in a ticket (THREAT-MODEL-SUPPORT.md SU-2, SU-5). Null in `$text` always comes with an error. */
final class SupportText
{
    public const int SUBJECT_MAX = 150;
    public const int MESSAGE_MAX = 5000;
    public const string REQUIRED = 'required';
    public const string TOO_LONG = 'too_long';
    public const string INVALID = 'invalid';
    public const string CARD_NUMBER = 'card_number';

    private function __construct()
    {
    }

    /** @return array{?string, ?string} the text and what is wrong with it */
    public static function line(mixed $value, int $max = self::SUBJECT_MAX): array
    {
        return self::check($value, $max, '/[\p{Cc}\p{Zl}\p{Zp}]/u');
    }

    /** @return array{?string, ?string} new lines and tabs are kept */
    public static function message(mixed $value): array
    {
        return self::check(is_string($value) ? str_replace(["\r\n", "\r"], "\n", $value) : $value, self::MESSAGE_MAX, '/[^\P{Cc}\n\t]/u');
    }

    /** @return array{?string, ?string} */
    private static function check(mixed $value, int $max, string $forbidden): array
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return [null, $value === null ? self::REQUIRED : self::INVALID];
        }
        $text = trim($value);
        if ($text === '') {
            return [null, self::REQUIRED];
        }
        if (mb_strlen($text) > $max) {
            return [null, self::TOO_LONG];
        }
        // Marks that turn text around can make it read as something else.
        if (preg_match($forbidden, $text) !== 0 || preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) !== 0) {
            return [null, self::INVALID];
        }

        return self::holdsCardNumber($text) ? [null, self::CARD_NUMBER] : [$text, null];
    }

    /** 15 to 19 digits that start like a payment card and pass its check digit, also with spaces or dashes between them. */
    private static function holdsCardNumber(string $text): bool
    {
        // The marks for bold and italic are not shown, so they must not hide a number either.
        $text = str_replace(['*', '_', '\\'], '', $text);
        if (preg_match_all('/(?<![0-9])[2-6](?:[ -]?[0-9]){14,18}(?![0-9])/', $text, $found) < 1) {
            return false;
        }
        foreach ($found[0] as $candidate) {
            $sum = 0;
            foreach (array_reverse(str_split(str_replace([' ', '-'], '', $candidate))) as $place => $digit) {
                $value = (int) $digit * ($place % 2 === 1 ? 2 : 1);
                $sum += $value > 9 ? $value - 9 : $value;
            }
            if ($sum % 10 === 0) {
                return true;
            }
        }

        return false;
    }
}
