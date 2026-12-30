<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Support;

use PaxofiCloud\Domain\Staff\StaffRole;

/** Who a support ticket is for (THREAT-MODEL-SUPPORT.md SU-7). */
enum Department: string
{
    case Billing = 'billing';
    case Technical = 'technical';
    case Sales = 'sales';
    case Abuse = 'abuse';

    /** @return list<StaffRole> who hears about a ticket that nobody is responsible for yet */
    public function team(): array
    {
        return match ($this) {
            self::Billing => [StaffRole::Support, StaffRole::Billing],
            self::Technical => [StaffRole::Support, StaffRole::ProvisioningOperator],
            self::Sales => [StaffRole::Support],
            self::Abuse => [StaffRole::Support, StaffRole::Abuse],
        };
    }
}
