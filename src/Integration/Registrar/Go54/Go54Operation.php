<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Registrar\RegistrarAction;

/**
 * Every go54 call this adapter may make, with its method, path and the
 * registrar action it performs. A request can only be built from one of
 * these, so a write can never go out under a read's name (DR-4). Today only
 * the five reads of the API check (two GETs; the price calls POST a fixed form body, as go54's samples do) (GO-10); writes come with the provisioning
 * engine (GO-6). `/version` is not here: go54 refuses it for reseller
 * connections ("Action is not allowed").
 */
enum Go54Operation: string
{
    case Credits = 'credits';
    case Tlds = 'tlds';
    case PricingRegister = 'pricing_register';
    case PricingRenew = 'pricing_renew';
    case PricingTransfer = 'pricing_transfer';

    /**
     * A made-up name for go54's required `domain` parameter on the price
     * calls (GO-10, from go54's API docs). Fixed in code, never a customer's.
     */
    public const string PRICE_CHECK_DOMAIN = 'paxofi-price-check.com';

    /** @return array{string, string, RegistrarAction} */
    public function spec(): array
    {
        return match ($this) {
            self::Credits => ['GET', '/billing/credits', RegistrarAction::AccountBalance],
            self::Tlds => ['GET', '/tlds', RegistrarAction::PriceList],
            // go54 reads `domain` only from a form body, as in all its samples (GO-10, revised 9 Dec 2026).
            self::PricingRegister => ['POST', '/order/pricing/domains/register', RegistrarAction::PriceList],
            self::PricingRenew => ['POST', '/order/pricing/domains/renew', RegistrarAction::PriceList],
            self::PricingTransfer => ['POST', '/order/pricing/domains/transfer', RegistrarAction::PriceList],
        };
    }

    /** @return array<string, string>|null the fixed form body of the call; null for a bodyless GET */
    public function form(): ?array
    {
        return match ($this) {
            self::PricingRegister, self::PricingRenew, self::PricingTransfer => ['domain' => self::PRICE_CHECK_DOMAIN],
            self::Credits, self::Tlds => null,
        };
    }
}
