<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Orders;

/** Why staff released an order held for fraud review (THREAT-MODEL-PROVISIONING.md PV-60): a fixed list, so the audit log never holds free text. */
enum FraudReleaseReason: string
{
    case CustomerConfirmed = 'customer_confirmed';
    case PaymentConfirmed = 'payment_confirmed';
    case KnownCustomer = 'known_customer';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::CustomerConfirmed => 'Confirmed with the customer',
            self::PaymentConfirmed => 'Payment confirmed with the gateway',
            self::KnownCustomer => 'Known customer',
            self::Other => 'Other',
        };
    }
}
