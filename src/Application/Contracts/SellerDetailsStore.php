<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/**
 * The one stored set of seller details for invoices and credit notes
 * (THREAT-MODEL-PAYMENTS.md PD-4, PD-10). Values are returned as stored;
 * SellerDetails::fromSettings validates them on every read (PT-69).
 */
interface SellerDetailsStore
{
    /**
     * @return ?array{name: string, address: string, rc: string, tin: string, vat: string, email: string, updated_at: \DateTimeImmutable}
     *         the address lines joined with "|"; an unset optional value is ''; null when never saved
     */
    public function current(): ?array;

    /** @param array{name: string, address: string, rc: string, tin: string, vat: string, email: string} $settings '' for an unset optional value */
    public function save(array $settings, string $staffId, \DateTimeImmutable $now): void;
}
