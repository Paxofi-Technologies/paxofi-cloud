<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

/**
 * Paxofi's own details on invoices and credit notes (payments threat model
 * PD-4), entered on the staff console's Seller details page (PD-10) and
 * never in the repository. Name, address and TIN are required: without them
 * no PDF is produced (PT-58). Checked on save and on every read (PT-69).
 */
final readonly class SellerDetails
{
    /** @param list<string> $address */
    private function __construct(
        public string $name,
        public array $address,
        public ?string $rcNumber,
        public string $tin,
        public ?string $vatNumber,
        public ?string $email,
    ) {
    }

    /**
     * @param array{name?: string, address?: string, rc?: string, tin?: string, vat?: string, email?: string} $settings
     *        the address is one string with lines separated by "|"
     * @return ?self null when a required value is missing or a value is not plain printable text
     */
    public static function fromSettings(array $settings): ?self
    {
        $value = static function (string $key, int $max) use ($settings): string|false|null {
            $v = trim($settings[$key] ?? '');
            if ($v === '') {
                return null;
            }
            if (!mb_check_encoding($v, 'UTF-8') || mb_strlen($v) > $max || preg_match('/[\p{Cc}\p{Cf}]/u', $v) === 1) {
                return false;
            }

            return $v;
        };
        $name = $value('name', 120);
        $address = $value('address', 400);
        $tin = $value('tin', 32);
        $rc = $value('rc', 32);
        $vat = $value('vat', 32);
        $email = $value('email', 254);
        if (!is_string($name) || !is_string($address) || !is_string($tin) || $rc === false || $vat === false || $email === false) {
            return null;
        }
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $lines = array_values(array_filter(array_map('trim', explode('|', $address)), static fn (string $l): bool => $l !== ''));
        if ($lines === [] || count($lines) > 5) {
            return null;
        }

        return new self($name, $lines, $rc, $tin, $vat, $email);
    }
}
