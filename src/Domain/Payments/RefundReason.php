<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Payments;

/** Why a refund was raised (PY-22): a fixed list, so reports and the audit log never hold free text. */
enum RefundReason: string
{
    case CustomerRequest = 'customer_request';
    case DuplicatePayment = 'duplicate_payment';
    case NotDelivered = 'not_delivered';
    case ProvisioningFailed = 'provisioning_failed';
    case Goodwill = 'goodwill';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::CustomerRequest => 'Customer request',
            self::DuplicatePayment => 'Duplicate payment',
            self::NotDelivered => 'Not delivered',
            self::ProvisioningFailed => 'Provisioning failed',
            self::Goodwill => 'Goodwill',
            self::Other => 'Other',
        };
    }
}
