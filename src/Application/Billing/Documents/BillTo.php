<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

/** The invoice's bill-to snapshot as printed (PD-5): never the phone number. */
final readonly class BillTo
{
    public function __construct(
        public string $name,
        public ?string $company,
        public string $line1,
        public ?string $line2,
        public string $city,
        public string $region,
        public ?string $postcode,
        public string $country,
        public ?string $tin,
    ) {
    }

    /** @return list<string> the address block, one entry per printed line */
    public function lines(): array
    {
        $place = trim($this->city . ', ' . $this->region . ($this->postcode !== null ? ' ' . $this->postcode : ''), ', ');

        return array_values(array_filter([$this->name, $this->company, $this->line1, $this->line2, $place, $this->country], static fn (?string $l): bool => $l !== null && $l !== ''));
    }
}
