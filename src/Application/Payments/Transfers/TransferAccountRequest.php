<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\Transfers;

/**
 * What Paystack is given to open a transfer account (THREAT-MODEL-PAYMENTS.md
 * BT-2): the billing name split in two, the billing phone and the email of
 * the member who asked. Never a BVN or the customer's own bank account (BT-3).
 */
final readonly class TransferAccountRequest
{
    public function __construct(
        public string $email,
        #[\SensitiveParameter] public string $firstName,
        #[\SensitiveParameter] public string $lastName,
        #[\SensitiveParameter] public string $phone,
    ) {
    }

    /**
     * Paystack asks for a first and a last name. A billing name with one word
     * uses it for both, so nothing is invented.
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $fullName): array
    {
        $words = preg_split('/\s+/u', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            throw new \InvalidArgumentException('A billing name is needed.');
        }
        $last = count($words) > 1 ? (string) array_pop($words) : $words[0];

        return [implode(' ', $words), $last];
    }
}
