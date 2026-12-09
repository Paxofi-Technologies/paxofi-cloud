<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Registrar\RegistrarAction;

/**
 * Every go54 call this adapter may make, with its method, path and the
 * registrar action it performs. A request can only be built from one of
 * these, so a write can never go out under a read's name (DR-4). Today only
 * the three GET reads of the API check (GO-10); writes come with the provisioning
 * engine (GO-6). `/version` is not here: go54 refuses it for reseller
 * connections ("Action is not allowed").
 */
enum Go54Operation: string
{
    case Credits = 'credits';
    case Tlds = 'tlds';
    case TldPricing = 'tld_pricing';

    /** @return array{string, string, RegistrarAction} */
    public function spec(): array
    {
        return match ($this) {
            self::Credits => ['GET', '/billing/credits', RegistrarAction::AccountBalance],
            self::Tlds => ['GET', '/tlds', RegistrarAction::PriceList],
            // Every extension's register, renew and transfer price in one call, with no parameter:
            // the call go54's own WHMCS module uses for prices (GO-10, revised 9 Dec 2026).
            self::TldPricing => ['GET', '/tlds/pricing', RegistrarAction::PriceList],
        };
    }
}
