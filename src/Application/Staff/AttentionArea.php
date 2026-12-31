<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff;

use PaxofiCloud\Domain\Staff\Permission;

/**
 * The staff console menu pages that show how much waits for staff (identity
 * §6.39, T-86). Each value is the page's id in the console. A member sees a
 * page's count only when they hold every permission it needs: the one that
 * opens the page, and the one that acts on what is counted.
 */
enum AttentionArea: string
{
    /** Tickets waiting for our answer. */
    case Support = 'support';
    /** Orders held for a staff check (fraud review, every paid transfer in) or with a provisioning job that needs staff. */
    case Orders = 'orders';
    /** Refunds waiting for a second person's approval, or for two people to say whether the gateway paid them. */
    case Refunds = 'refunds';
    /** Proposals to give an existing domain to a customer, waiting for a second person. */
    case ExistingDomains = 'existing-domains';
    /** Two-step reset requests waiting for a second person within their 24 hours. */
    case MfaResets = 'mfa-resets';
    /** Differences from the nightly reconciliation that nobody has looked at. */
    case Reconciliation = 'reconciliation';
    /** Requests to turn a switch on, waiting for a second person within their 24 hours. */
    case Switches = 'switches';
    /** Super Admin grants waiting for a second staff manager. */
    case Staff = 'staff';

    /** @return non-empty-list<Permission> */
    public function needs(): array
    {
        return match ($this) {
            self::Support => [Permission::TicketReply],
            self::Orders => [Permission::CustomerView, Permission::ProvisioningJobManage],
            self::Refunds => [Permission::RefundIssue, Permission::RefundApprove],
            self::ExistingDomains => [Permission::CustomerView, Permission::DomainsLink],
            self::MfaResets => [Permission::CustomerMfaReset],
            self::Reconciliation => [Permission::ReportsView],
            self::Switches => [Permission::OperationsSwitchesView, Permission::OperationsSwitchesManage],
            self::Staff => [Permission::StaffManage],
        };
    }
}
