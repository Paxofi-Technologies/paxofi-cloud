<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Identity;

/**
 * One thing a member of a customer account may do (THREAT-MODEL-IDENTITY
 * §6.33, T-69). Values are stable: the session API and logs use them.
 */
enum CustomerPermission: string
{
    case OrdersView = 'orders.view';
    case DomainsView = 'domains.view';
    case BillingView = 'billing.view';
    case PaymentsMake = 'payments.make';
    case OrdersPlace = 'orders.place';
    case OrdersCancel = 'orders.cancel';
    case DomainsManage = 'domains.manage';
    case BillingDetails = 'account.billing_details';
    // THREAT-MODEL-HOSTING.md HO-33: see the account's hosting; open cPanel and mailboxes.
    case HostingView = 'hosting.view';
    case HostingManage = 'hosting.manage';
    // THREAT-MODEL-SUPPORT.md SU-1: read the account's support tickets; open, answer and close them.
    case SupportView = 'support.view';
    case SupportManage = 'support.manage';
}
