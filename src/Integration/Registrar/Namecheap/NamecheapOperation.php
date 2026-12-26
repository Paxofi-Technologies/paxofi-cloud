<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Namecheap;

use PaxofiCloud\Application\Registrar\RegistrarAction;

/**
 * Every Namecheap command this adapter may send, with the registrar action it
 * performs. A request can only be built from one of these, so a write can
 * never go out under a read's name (DR-4). Writes are added here, each with
 * its write action, when the registration flows need them
 * (THREAT-MODEL-PROVISIONING.md PV-77).
 */
enum NamecheapOperation: string
{
    case GetPricing = 'namecheap.users.getPricing';
    case DomainsCheck = 'namecheap.domains.check';
    case DomainsCreate = 'namecheap.domains.create';
    case DomainsGetInfo = 'namecheap.domains.getInfo';
    case DomainsGetList = 'namecheap.domains.getList';
    case DomainsGetContacts = 'namecheap.domains.getContacts';
    case DomainsRenew = 'namecheap.domains.renew';
    case WhoisguardGetList = 'namecheap.whoisguard.getList';
    case WhoisguardEnable = 'namecheap.whoisguard.enable';
    case WhoisguardDisable = 'namecheap.whoisguard.disable';
    case DnsSetCustom = 'namecheap.domains.dns.setCustom';

    public function action(): RegistrarAction
    {
        return match ($this) {
            self::GetPricing => RegistrarAction::PriceList,
            // PV-379: is the name free; buys nothing.
            self::DomainsCheck => RegistrarAction::Availability,
            self::DomainsCreate => RegistrarAction::Register,
            self::DomainsGetInfo => RegistrarAction::DomainDetails,
            // THREAT-MODEL-EXISTING-DOMAINS.md ED-1: reads.
            self::DomainsGetList, self::DomainsGetContacts => RegistrarAction::DomainDetails,
            // PV-158: a renewal spends money, so it is a write.
            self::DomainsRenew => RegistrarAction::Renew,
            // PV-132, PV-133: the list is a read; enable and disable are privacy writes.
            self::WhoisguardGetList => RegistrarAction::DomainDetails,
            self::WhoisguardEnable, self::WhoisguardDisable => RegistrarAction::Privacy,
            // PV-212: setting name servers is a write.
            self::DnsSetCustom => RegistrarAction::NameServers,
        };
    }
}
