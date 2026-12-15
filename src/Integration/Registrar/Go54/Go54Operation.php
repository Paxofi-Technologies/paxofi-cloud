<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Registrar\RegistrarAction;

/**
 * Every go54 call this adapter may make, with its method, path and the
 * registrar action it performs. A request can only be built from one of
 * these, so a write can never go out under a read's name (DR-4). The three
 * GET reads of the API check (GO-10, probes()), the registration calls of
 * the provisioning engine (PV-24, PV-57): register (a write) and the
 * approved domain sync read, whose `{domain}` is filled only with a checked
 * domain name, and the availability lookup (GO-14), which the API check also makes
 * with a fixed made-up name (GO-15), the renew call (PV-195, a write) and
 * the name server update (PV-214, a write).
 * `/version` is not here: go54 refuses it for reseller connections
 * ("Action is not allowed").
 */
enum Go54Operation: string
{
    case Credits = 'credits';
    case Tlds = 'tlds';
    case TldPricing = 'tld_pricing';
    case Register = 'register';
    case DomainSync = 'domain_sync';
    case Lookup = 'lookup';
    case Renew = 'renew';
    case NameServers = 'nameservers';

    /** @return array{string, string, RegistrarAction} */
    public function spec(): array
    {
        return match ($this) {
            self::Credits => ['GET', '/billing/credits', RegistrarAction::AccountBalance],
            self::Tlds => ['GET', '/tlds', RegistrarAction::PriceList],
            // Every extension's register, renew and transfer price in one call, with no parameter:
            // the call go54's own WHMCS module uses for prices (GO-10, revised 9 Dec 2026).
            self::TldPricing => ['GET', '/tlds/pricing', RegistrarAction::PriceList],
            // PV-24: the register call of go54's approved actions (fields per PV-59).
            self::Register => ['POST', '/order/domains/register', RegistrarAction::Register],
            // PV-57: go54's approved "Sync the details of a domain"; a POST, but a read (status and expiry).
            self::DomainSync => ['POST', '/domains/{domain}/sync', RegistrarAction::DomainDetails],
            // GO-14: the availability lookup go54's module makes; a POST, but a read.
            self::Lookup => ['POST', '/domains/lookup', RegistrarAction::Availability],
            // PV-195: the renew call of go54's approved actions; a write.
            self::Renew => ['POST', '/order/domains/renew', RegistrarAction::Renew],
            // PV-214: go54's approved "Update the Nameservers of a Domain"; a write.
            self::NameServers => ['POST', '/domains/{domain}/nameservers', RegistrarAction::NameServers],
        };
    }

    /**
     * The calls the API check may make (GO-10): parameterless reads, plus the
     * availability lookup with a fixed made-up name (GO-15). The registration
     * calls are never probed.
     *
     * @return list<self>
     */
    public static function probes(): array
    {
        return [self::Credits, self::Tlds, self::TldPricing, self::Lookup];
    }
}
