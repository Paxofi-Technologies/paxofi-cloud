<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Registrar\RegistrarAction;

/**
 * Every go54 call this adapter may make, with its method, path and the
 * registrar action it performs. A request can only be built from one of
 * these, so a write can never go out under a read's name (DR-4). Today only
 * the six reads of the API check (GO-10); writes come with the provisioning
 * engine (GO-6).
 */
enum Go54Operation: string
{
    case Version = 'version';
    case Credits = 'credits';
    case Tlds = 'tlds';
    case PricingRegister = 'pricing_register';
    case PricingRenew = 'pricing_renew';
    case PricingTransfer = 'pricing_transfer';

    /** @return array{string, string, RegistrarAction} */
    public function spec(): array
    {
        return match ($this) {
            // The API version is account-independent metadata: classed as the price-list read.
            self::Version => ['GET', '/version', RegistrarAction::PriceList],
            self::Credits => ['GET', '/billing/credits', RegistrarAction::AccountBalance],
            self::Tlds => ['GET', '/tlds', RegistrarAction::PriceList],
            self::PricingRegister => ['GET', '/order/pricing/domains/register', RegistrarAction::PriceList],
            self::PricingRenew => ['GET', '/order/pricing/domains/renew', RegistrarAction::PriceList],
            self::PricingTransfer => ['GET', '/order/pricing/domains/transfer', RegistrarAction::PriceList],
        };
    }
}
