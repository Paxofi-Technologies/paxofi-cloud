<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Staff;

/**
 * One staff capability from SRS §2.2 (ACC-005; threat model §6.16, T-32).
 * Values are stable: audit events and alerts key on them. There is no
 * wildcard and no "admin" permission.
 */
enum Permission: string
{
    case CustomerView = 'customer.view';
    case CustomerViewAs = 'customer.view_as';
    // Identity §6.35 (IAM-013): schedule the delayed removal of a customer's two-step verification.
    case CustomerMfaReset = 'customer.mfa_reset';
    case TicketReply = 'ticket.reply';
    case RefundIssue = 'billing.refund.issue';
    case RefundApprove = 'billing.refund.approve';
    case ProvisioningJobManage = 'provisioning.job.manage';
    // THREAT-MODEL-EXISTING-DOMAINS.md ED-19: propose and approve which customer a domain we already hold belongs to.
    case DomainsLink = 'domains.link';
    case ServiceSuspendBilling = 'service.suspend.billing';
    case ServiceSuspendOperations = 'service.suspend.operations';
    case ServiceSuspendAbuse = 'service.suspend.abuse';
    // THREAT-MODEL-HOSTING.md HO-54: stop a hosting account at once for abuse or another reason, and lift that.
    case HostingSuspend = 'hosting.suspend';
    // THREAT-MODEL-HOSTING.md HO-83: approve that the files of ended hosting are deleted.
    case HostingDelete = 'hosting.delete';
    case ServiceTerminate = 'service.terminate';
    case CatalogueManage = 'catalogue.manage';
    case CatalogueView = 'catalogue.view';
    case ReportsView = 'reports.view';
    case StaffManage = 'staff.manage';
    case ProviderCredentialsManage = 'provider_credentials.manage';
    case SettingsManage = 'settings.manage';
    // Operating switches (THREAT-MODEL-OPERATING-SWITCHES.md OS-8): read the switch page; turn switches off, ask for and approve turning them on.
    case OperationsSwitchesView = 'operations.switches.view';
    case OperationsSwitchesManage = 'operations.switches.manage';
    case AuditView = 'audit.view';
    case AuditViewOwn = 'audit.view_own';
}
