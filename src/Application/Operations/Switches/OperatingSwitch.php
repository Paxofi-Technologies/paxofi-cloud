<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

use PaxofiCloud\Application\Domains\Contacts\DomainContacts;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewal;
use PaxofiCloud\Application\Domains\TransferIn\DomainTransferIn;
use PaxofiCloud\Application\Domains\TransferOut\DomainTransferOut;
use PaxofiCloud\Application\Extensions\RegistrarChoice;

/**
 * The catalogue of operating switches (THREAT-MODEL-OPERATING-SWITCHES.md
 * OS-1, OS-2). The admin page and API are built from these cases, so a new
 * switch appears in the console as soon as its case is added; a test fails
 * when a case has no label, no help text or no guard that reads it.
 */
enum OperatingSwitch: string
{
    case RegistrarWrites = 'registrar_writes';
    case DnsWrites = 'dns_writes';
    case Renewals = 'renewals';
    case TransfersIn = 'transfers_in';
    case TransfersOut = 'transfers_out';
    case ContactChanges = 'contact_changes';
    case NewOrders = 'new_orders';
    // THREAT-MODEL-HOSTING.md HO-6, HO-32.
    case HostingWrites = 'hosting_writes';
    // THREAT-MODEL-HOSTING.md HO-90.
    case HostingDeletions = 'hosting_deletions';
    // THREAT-MODEL-HOSTING.md HO-93.
    case HostingSales = 'hosting_sales';
    // THREAT-MODEL-PROVISIONING.md PV-402.
    case OutsideDns = 'outside_dns';
    // THREAT-MODEL-EXISTING-DOMAINS.md ED-20.
    case DomainMatching = 'domain_matching';
    // THREAT-MODEL-PAYMENTS.md TF-12.
    case TopUp = 'top_up';
    // THREAT-MODEL-PAYMENTS.md BT-13.
    case BankTransferAccounts = 'bank_transfer_accounts';
    // THREAT-MODEL-PAYMENTS.md MC-9.
    case ManualBankCredit = 'manual_bank_credit';
    // THREAT-MODEL-PROVISIONING.md PV-393: off means two-step verification is required.
    case PasswordOnlyDomainChanges = 'password_only_domain_changes';
    // THREAT-MODEL-ABUSE-REPORTS.md AB-1.
    case AbuseForm = 'abuse_form';

    /** One switch per registrar, or one for everything. */
    public function perRegistrar(): bool
    {
        return match ($this) {
            self::RegistrarWrites, self::DnsWrites, self::HostingWrites, self::HostingDeletions, self::HostingSales, self::OutsideDns, self::DomainMatching, self::TopUp, self::BankTransferAccounts, self::ManualBankCredit, self::PasswordOnlyDomainChanges, self::AbuseForm => false,
            self::Renewals, self::TransfersIn, self::TransfersOut, self::ContactChanges, self::NewOrders => true,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::RegistrarWrites => 'Registrar writes',
            self::DnsWrites => 'DNS writes',
            self::Renewals => 'Renewals',
            self::TransfersIn => 'Transfers in',
            self::TransfersOut => 'Transfers out (lock and transfer code)',
            self::ContactChanges => 'Owner contact changes',
            self::NewOrders => 'New domain orders',
            self::HostingWrites => 'Hosting changes',
            self::HostingDeletions => 'Hosting deletions',
            self::HostingSales => 'Hosting sales',
            self::OutsideDns => 'DNS for outside domains',
            self::DomainMatching => 'Automatic linking of existing domains',
            self::TopUp => 'Top up',
            self::BankTransferAccounts => 'Bank transfer accounts',
            self::ManualBankCredit => 'Manual bank credit',
            self::PasswordOnlyDomainChanges => 'Domain changes without two-step verification',
            self::AbuseForm => 'Public abuse report form',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::RegistrarWrites => 'Every change at a registrar that can spend money or change a domain: registering, renewing, transferring, name servers, lock and privacy. Off stops them all; waiting jobs go to staff.',
            self::DnsWrites => 'Changes to the zones on our own name servers. Off stops them; customers\' changes wait.',
            self::Renewals => 'Customers can renew domains held at this registrar, and auto-renew runs there.',
            self::TransfersIn => 'Customers can order a transfer of a domain to us at this registrar.',
            self::TransfersOut => 'Customers can unlock their domains at this registrar and have the transfer code emailed to the account owner.',
            self::ContactChanges => 'Customers can change the owner contact details of their domains at this registrar. The registrar then emails the new owner address to confirm it.',
            self::NewOrders => 'Which registrars get new domain orders. On: the cheapest registrar that is on gets the order. Backup only: used only when the chosen registrar is down. Off: no new orders; paid orders still complete. Paused: no new orders, and paid orders not yet sent wait. Domains customers already own are not affected.',
            self::HostingWrites => 'Creating web hosting accounts on our hosting servers. Off stops it; paid orders go to staff. Customers can still open the hosting they already have.',
            self::HostingDeletions => 'Deleting the accounts of ended hosting that staff approved on Hosting accounts, with their files, mailboxes and databases. Off stops it at once; approved accounts wait. "Hosting changes" must be on too.',
            self::HostingSales => 'Who can buy new web hosting. On: every customer. Test customers only: just the accounts staff named. Off: nobody. Hosting customers already have is not affected: it still renews and can change plan. "Hosting changes" must be on too, or paid orders go to staff.',
            self::OutsideDns => 'Who can add a domain registered with another company and manage its DNS here, free, up to 10 each. On: every customer. Test customers only: just the accounts staff named. Off: nobody can add one; those already added keep working. "DNS writes" must be on too, or changes wait.',
            self::DomainMatching => 'A domain already in our registrar accounts goes to the customer whose confirmed email is the owner email at the registrar. Off: such domains wait for staff on the Existing domains page. Add the emails that belong to Paxofi or are shared there first; it cannot be turned on without them.',
            self::TopUp => 'Customers can add money to their account credit with Paystack or Flutterwave. Off stops new top-ups; a payment already started is still added, and customers can still spend their credit.',
            self::BankTransferAccounts => 'Customers can get their own Paystack bank account number and pay into their account credit by bank transfer. Off stops new account numbers; money sent to numbers already given out is still added to credit.',
            self::ManualBankCredit => 'Staff can record money a customer paid by hand into a Paxofi bank account as account credit. A second member approves every credit after finding it in our own bank statement. Off stops new requests and approvals; taking a credit back still works.',
            self::PasswordOnlyDomainChanges => 'Off (recommended): customers must turn on two-step verification before they can change name servers, unlock a domain, get its transfer code or change its owner contact. On: their password alone is enough, so a stolen password could move a domain. Customers with two-step on always give their code.',
            self::AbuseForm => 'Anybody can report a harmful website, domain or email address on the website. Off: the page shows abuse@paxofi.com instead. Before turning it on, the lawyer must have approved the words about it in the policies, and two people should have the Abuse role. Staff can add reports that came by email either way.',
        };
    }

    /**
     * OS-3: the registrars whose calls are built for this switch in this
     * environment (on staging, the simulator for every registrar). A global
     * switch has the single scope ''.
     *
     * @return list<string>
     */
    public function scopes(string $appEnv): array
    {
        return match ($this) {
            self::RegistrarWrites, self::DnsWrites, self::HostingWrites, self::HostingDeletions, self::HostingSales, self::OutsideDns, self::DomainMatching, self::TopUp, self::BankTransferAccounts, self::ManualBankCredit, self::PasswordOnlyDomainChanges, self::AbuseForm => [''],
            self::Renewals => DomainRenewal::renewableIn($appEnv),
            self::TransfersIn => DomainTransferIn::transferableIn($appEnv),
            self::TransfersOut => $appEnv === 'production' ? DomainTransferOut::PRODUCTION_LOCKS : RegistrarChoice::REGISTERS,
            self::ContactChanges => $appEnv === 'production' ? DomainContacts::PRODUCTION_CONTACTS : RegistrarChoice::REGISTERS,
            self::NewOrders => OrderScope::all(),
        };
    }

    /** OS-14: this switch has a setting (OrderLevel), not on or off. */
    public function hasLevels(): bool
    {
        return $this === self::NewOrders || $this === self::HostingSales || $this === self::OutsideDns;
    }

    /**
     * The settings this switch may have for a scope, loosest first; none for an on/off switch.
     *
     * @return list<OrderLevel>
     */
    public function levels(string $scope): array
    {
        return match ($this) {
            self::NewOrders => OrderScope::levels($scope),
            self::HostingSales, self::OutsideDns => [OrderLevel::On, OrderLevel::Test, OrderLevel::Off],
            default => [],
        };
    }

    /** True when the scope is valid for this switch here (OS-3, OS-T6). */
    public function allows(string $scope, string $appEnv): bool
    {
        return in_array($scope, $this->scopes($appEnv), true);
    }
}
