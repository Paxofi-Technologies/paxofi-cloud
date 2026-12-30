<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Reconciliation;

use PaxofiCloud\Domain\Staff\Permission;

/** What is compared (THREAT-MODEL-RECONCILIATION.md RC-2, RC-5, RC-7). */
enum Area: string
{
    case Payments = 'payments';
    case Domains = 'domains';
    case Hosting = 'hosting';

    /** RC-10: who may mark its differences as seen or solved. */
    public function permission(): Permission
    {
        return match ($this) {
            self::Payments => Permission::RefundIssue,
            self::Domains, self::Hosting => Permission::ProvisioningJobManage,
        };
    }
}
