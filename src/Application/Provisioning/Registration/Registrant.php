<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

use PaxofiCloud\Application\Domains\Contacts\DomainContact;

/**
 * The domain's registrant, also used as admin, tech and billing contact
 * (PV-17). Built from the invoice's frozen bill-to details and the account
 * owner's email; never stored, logged or audited by the handler.
 */
final readonly class Registrant
{
    /**
     * E.164 country codes are prefix-free: 1 and 7 are the only one-digit
     * codes, these are the two-digit ones, and every other code has three digits.
     */
    private const array TWO_DIGIT_CODES = [
        '20', '27', '30', '31', '32', '33', '34', '36', '39', '40', '41', '43', '44', '45', '46', '47', '48', '49',
        '51', '52', '53', '54', '55', '56', '57', '58', '60', '61', '62', '63', '64', '65', '66',
        '81', '82', '84', '86', '90', '91', '92', '93', '94', '95', '98',
    ];

    private function __construct(
        public string $firstName,
        public string $lastName,
        public ?string $company,
        public string $email,
        public string $address1,
        public ?string $address2,
        public string $city,
        public string $region,
        public string $postcode,
        public string $country,
        public string $phoneCountryCode,
        public string $phoneNumber,
    ) {
    }

    /** @return self|null null when anything required is missing or malformed (`registrant_invalid`) */
    public static function from(RegistrationLine $line): ?self
    {
        $name = self::text($line->billToName, 100);
        $line1 = self::text($line->billToLine1, 120);
        $city = self::text($line->billToCity, 80);
        $region = self::text($line->billToRegion, 80);
        $email = $line->ownerEmail;
        $phone = self::splitPhone($line->billToPhone);
        if ($name === null || $line1 === null || $city === null || $region === null || $phone === null
            || preg_match('/^[A-Z]{2}$/', $line->billToCountry) !== 1
            || $email === null || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $words = preg_split('/\s+/u', $name) ?: [$name];
        $last = count($words) > 1 ? (string) array_pop($words) : $name;
        $first = implode(' ', $words);

        return new self(
            $first,
            $last,
            self::optional($line->billToCompany, 100),
            $email,
            $line1,
            self::optional($line->billToLine2, 120),
            $city,
            $region,
            self::optional($line->billToPostcode, 20) ?? '',
            $line->billToCountry,
            $phone[0],
            $phone[1],
        );
    }

    /**
     * PV-322, PV-324: a contact the customer changed in My domains, already
     * checked by DomainContact. Null when the phone cannot be split.
     */
    public static function fromContact(DomainContact $contact): ?self
    {
        $phone = self::splitPhone($contact->phone);
        if ($phone === null) {
            return null;
        }
        $words = preg_split('/\s+/u', $contact->fullName) ?: [$contact->fullName];
        $last = count($words) > 1 ? (string) array_pop($words) : $contact->fullName;

        return new self(
            implode(' ', $words),
            $last,
            $contact->company,
            $contact->email,
            $contact->addressLine1,
            $contact->addressLine2,
            $contact->city,
            $contact->region,
            $contact->postcode,
            $contact->country,
            $phone[0],
            $phone[1],
        );
    }

    /** @return array{0: string, 1: string}|null calling code and national number of an E.164 number */
    public static function splitPhone(string $e164): ?array
    {
        if (preg_match('/^\+([1-9][0-9]{6,14})$/', $e164, $m) !== 1) {
            return null;
        }
        $digits = $m[1];
        $length = match (true) {
            $digits[0] === '1' || $digits[0] === '7' => 1,
            in_array(substr($digits, 0, 2), self::TWO_DIGIT_CODES, true) => 2,
            default => 3,
        };
        $number = substr($digits, $length);

        return strlen($number) >= 4 ? [substr($digits, 0, $length), $number] : null;
    }

    private static function text(?string $value, int $max): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || mb_strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return null;
        }

        return $value;
    }

    private static function optional(?string $value, int $max): ?string
    {
        return self::text($value, $max);
    }
}
