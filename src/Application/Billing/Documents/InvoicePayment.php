<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

/** The payment that paid an invoice, as printed (PD-5): never the gateway's transaction ID or fees. */
final readonly class InvoicePayment
{
    public function __construct(public \DateTimeImmutable $paidAt, public string $gateway, public string $reference)
    {
    }
}
