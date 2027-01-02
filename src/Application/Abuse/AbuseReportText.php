<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Abuse;

use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Support\SupportText;
use PaxofiCloud\Domain\Abuse\AbuseKind;

/** What may be written in a report (THREAT-MODEL-ABUSE-REPORTS.md AB-2), for the form and for staff. */
final class AbuseReportText
{
    public const int ADDRESS_MAX = 1000;
    private const int NAME_MAX = 100;

    private function __construct()
    {
    }

    /**
     * @param array<array-key, mixed> $data kind, address, details, name, email
     * @return array{?array{kind: AbuseKind, address: string, host: ?string, details: string, name: string, email: string}, array<string, string>} what was said, or what is wrong by field
     */
    public static function read(array $data): array
    {
        $kind = is_string($data['kind'] ?? null) ? AbuseKind::tryFrom($data['kind']) : null;
        [$address, $addressProblem] = self::address($data['address'] ?? null);
        [$details, $detailsProblem] = SupportText::message($data['details'] ?? null);
        [$name, $nameProblem] = SupportText::line($data['name'] ?? null, self::NAME_MAX);
        $email = self::email($data['email'] ?? null);
        if ($kind === null || $address === null || $details === null || $name === null || $email === null) {
            return [null, array_filter([
                'kind' => $kind === null ? SupportText::REQUIRED : null,
                'address' => $addressProblem,
                'details' => $detailsProblem,
                'name' => $nameProblem,
                'email' => $email === null ? SupportText::INVALID : null,
            ])];
        }

        return [['kind' => $kind, 'address' => $address, 'host' => ReportedAddress::host($address), 'details' => $details, 'name' => $name, 'email' => $email], []];
    }

    /** @return array{?string, ?string} the address as typed, and what is wrong with it. It may hold long numbers, so it is not checked for card numbers. */
    private static function address(mixed $value): array
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return [null, $value === null ? SupportText::REQUIRED : SupportText::INVALID];
        }
        $text = trim($value);
        if ($text === '') {
            return [null, SupportText::REQUIRED];
        }
        if (mb_strlen($text) > self::ADDRESS_MAX) {
            return [null, SupportText::TOO_LONG];
        }
        // An address has a dot or a colon in it; anything else is a sentence or a mistake.
        $wrong = preg_match('/[\s\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) !== 0 || strpbrk($text, '.:') === false;

        return $wrong ? [null, SupportText::INVALID] : [$text, null];
    }

    private static function email(mixed $value): ?string
    {
        try {
            return is_string($value) ? (new EmailAddress($value))->value : null;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
