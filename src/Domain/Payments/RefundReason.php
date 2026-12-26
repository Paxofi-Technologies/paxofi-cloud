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
    // Provisioning PV-63: rejecting an order held for fraud review.
    case SuspectedFraud = 'suspected_fraud';
    // THREAT-MODEL-HOSTING.md HO-42: made by the system only, with a smaller hosting plan.
    case PlanChange = 'plan_change';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::CustomerRequest => 'Customer request',
            self::DuplicatePayment => 'Duplicate payment',
            self::NotDelivered => 'Not delivered',
            self::ProvisioningFailed => 'Provisioning failed',
            self::Goodwill => 'Goodwill',
            self::SuspectedFraud => 'Suspected fraud',
            self::PlanChange => 'Smaller hosting plan',
            self::Other => 'Other',
        };
    }

    /** @return list<self> the reasons a staff member can give */
    public static function forStaff(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $r): bool => $r !== self::PlanChange));
    }

    public static function tryFromStaff(string $code): ?self
    {
        $reason = self::tryFrom($code);

        return $reason === self::PlanChange ? null : $reason;
    }
}
