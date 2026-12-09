<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

final readonly class InvoiceLine
{
    public function __construct(public string $description, public int $amountMinor, public int $taxMinor, public int $totalMinor)
    {
    }
}
