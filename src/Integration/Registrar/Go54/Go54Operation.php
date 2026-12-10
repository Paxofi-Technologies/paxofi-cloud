<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Registrar\RegistrarAction;

/**
 * Every go54 call this adapter may make, with its method, path and the
 * registrar action it performs. A request can only be built from one of
 * these, so a write can never go out under a read's name (DR-4). The three
 * GET reads of the API check (GO-10, probes()), and the registration calls
 * of the provisioning engine (PV-24): register (a write) and the domain
 * lookup, whose `{domain}` is filled only with a checked domain name.
 * `/version` is not here: go54 refuses it for reseller connections
 * ("Action is not allowed").
 */
enum Go54Operation: string
{
    case Credits = 'credits';
    case Tlds = 'tlds';
    case TldPricing = 'tld_pricing';
    case Register = 'register';
    case DomainInformation = 'domain_information';
    case Lookup = 'lookup';

    /** @return array{string, string, RegistrarAction} */
    public function spec(): array
    {
        return match ($this) {
            self::Credits => ['GET', '/billing/credits', RegistrarAction::AccountBalance],
            self::Tlds => ['GET', '/tlds', RegistrarAction::PriceList],
            // Every extension's register, renew and transfer price in one call, with no parameter:
            // the call go54's own WHMCS module uses for prices (GO-10, revised 9 Dec 2026).
            self::TldPricing => ['GET', '/tlds/pricing', RegistrarAction::PriceList],
            // PV-24: the calls go54's own WHMCS module makes to register and to look a domain up.
            self::Register => ['POST', '/order/domains/register', RegistrarAction::Register],
            self::DomainInformation => ['GET', '/domains/{domain}/information', RegistrarAction::DomainDetails],
            // GO-14: the availability lookup go54's module makes; a POST, but a read.
            self::Lookup => ['POST', '/domains/lookup', RegistrarAction::Availability],
        };
    }

    /**
     * The calls the API check may make (GO-10): parameterless reads only. The
     * registration calls are never probed.
     *
     * @return list<self>
     */
    public static function probes(): array
    {
        return [self::Credits, self::Tlds, self::TldPricing];
    }
}
