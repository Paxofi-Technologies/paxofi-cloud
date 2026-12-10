<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Payments;

/**
 * Why staff cancelled an unpaid order (THREAT-MODEL-PAYMENTS.md SC-2): a fixed list, so the audit log
 * never holds free text. The reason is never sent to the customer (SC-3, PT-76).
 */
enum OrderCancelReason: string
{
    case CustomerRequest = 'customer_request';
    case DuplicateOrder = 'duplicate_order';
    case PricingError = 'pricing_error';
    case SuspectedFraud = 'suspected_fraud';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::CustomerRequest => 'Customer request',
            self::DuplicateOrder => 'Duplicate order',
            self::PricingError => 'Pricing error',
            self::SuspectedFraud => 'Suspected fraud',
            self::Other => 'Other',
        };
    }
}
