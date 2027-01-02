<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff;

use PaxofiCloud\Domain\Staff\Permission;

/**
 * The staff console menu pages that show how much waits for staff (identity
 * §6.39, T-86). Each value is the page's id in the console. A member sees a
 * page's count only when they hold every permission it needs: the one that
 * opens the page, and the one that acts on what is counted. Orders holds two
 * kinds of work acted on under different permissions, so it also needs one of
 * those (actsWithAnyOf) and counts only the kinds the member may act on.
 */
enum AttentionArea: string
{
    /** Tickets waiting for our answer. */
    case Support = 'support';
    /** Abuse reports that nobody has taken. */
    case AbuseReports = 'abuse-reports';
    /**
     * Orders held for a staff check (fraud review, every paid transfer in) or with a provisioning job that needs staff,
     * and orders with a completed outside refund nobody has asked to record yet (payments ER-11).
     */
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
            self::AbuseReports => [Permission::ServiceSuspendAbuse],
            // The page; what acts on its counts is in actsWithAnyOf().
            self::Orders => [Permission::CustomerView],
            self::Refunds => [Permission::RefundIssue, Permission::RefundApprove],
            self::ExistingDomains => [Permission::CustomerView, Permission::DomainsLink],
            self::MfaResets => [Permission::CustomerMfaReset],
            self::Reconciliation => [Permission::ReportsView],
            self::Switches => [Permission::OperationsSwitchesView, Permission::OperationsSwitchesManage],
            self::Staff => [Permission::StaffManage],
        };
    }

    /**
     * For a page whose counted work is acted on under more than one permission:
     * the member needs at least one of these as well as every permission in
     * needs(). Empty for a page whose needs() already names its action.
     *
     * @return list<Permission>
     */
    public function actsWithAnyOf(): array
    {
        return match ($this) {
            // Holds and provisioning jobs (PV-25, PV-287); asking to record an outside refund (ER-11).
            self::Orders => [Permission::ProvisioningJobManage, Permission::RefundIssue],
            default => [],
        };
    }
}
