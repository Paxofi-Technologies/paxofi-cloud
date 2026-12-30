<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Reconciliation;

/** What can differ (THREAT-MODEL-RECONCILIATION.md RC-3 to RC-7). */
enum DifferenceKind: string
{
    /** Paid at the gateway, not here; its check was brought forward. */
    case PaymentMissed = 'payment_missed';
    /** Our kind of reference, but no such payment here. */
    case PaymentUnknown = 'payment_unknown';
    /** No reference of ours. */
    case PaymentNotOurs = 'payment_not_ours';
    case PaymentAmount = 'payment_amount';
    case PaymentTwice = 'payment_twice';
    /** Booked here, not a success at the gateway. */
    case PaymentNotThere = 'payment_not_there';
    case DomainNotThere = 'domain_not_there';
    case DomainNotOurs = 'domain_not_ours';
    case DomainExpiry = 'domain_expiry';
    case HostingNotThere = 'hosting_not_there';
    case HostingNotOurs = 'hosting_not_ours';
    /** We deleted it, or it never started, and its account is still on the server. */
    case HostingLeftOver = 'hosting_left_over';
    case HostingStopped = 'hosting_stopped';

    /** Money or a customer's service may be lost. A missed payment starts as not serious (RC-3). */
    public function critical(): bool
    {
        return match ($this) {
            self::PaymentUnknown, self::PaymentAmount, self::PaymentTwice, self::PaymentNotThere, self::DomainNotThere, self::HostingNotThere => true,
            default => false,
        };
    }

    /** RC-11: false when another email already told staff. */
    public function emailed(): bool
    {
        return $this !== self::DomainNotThere;
    }
}
