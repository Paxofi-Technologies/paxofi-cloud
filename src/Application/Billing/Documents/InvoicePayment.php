<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

/** The payment that paid an invoice, as printed (PD-5): never the gateway's transaction ID or fees. */
final readonly class InvoicePayment
{
    /** Payments AR-1: paid from the customer's account credit; there is no gateway or reference. */
    public const string ACCOUNT_CREDIT = 'account_credit';

    public function __construct(public \DateTimeImmutable $paidAt, public string $gateway, public string $reference)
    {
    }
}
