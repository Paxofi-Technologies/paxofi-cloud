<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Registrar\RegistrarAction;

/**
 * Every go54 call this adapter may make, with its method, path and the
 * registrar action it performs. A request can only be built from one of
 * these, so a write can never go out under a read's name (DR-4). Today only
 * the five GET reads of the API check (GO-10); writes come with the provisioning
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
     * The value of go54's required `domain` parameter on each price call
     * (GO-10): fixed in code, never a customer's. go54 documents it only as
     * "required, text" and refused `paxofi-price-check.com` with "The param is
     * required" although its log shows the value, so each call tries one
     * format without a hyphen: a whole domain, the extension alone, the name
     * alone. One run shows which form go54 accepts.
     */
    public const array PRICE_CHECK_DOMAINS = [
        'pricing_register' => 'paxofipricecheck.com',
        'pricing_renew' => 'com',
        'pricing_transfer' => 'paxofipricecheck',
    ];

    /** @return array{string, string, RegistrarAction} */
    public function spec(): array
    {
        return match ($this) {
            self::Credits => ['GET', '/billing/credits', RegistrarAction::AccountBalance],
            self::Tlds => ['GET', '/tlds', RegistrarAction::PriceList],
            // go54's docs list the price calls as GET; a POST is 404 (GO-10, revised 9 Dec 2026).
            self::PricingRegister => ['GET', '/order/pricing/domains/register', RegistrarAction::PriceList],
            self::PricingRenew => ['GET', '/order/pricing/domains/renew', RegistrarAction::PriceList],
            self::PricingTransfer => ['GET', '/order/pricing/domains/transfer', RegistrarAction::PriceList],
        };
    }

    /** @return array<string, string> the fixed query parameters of the call */
    public function query(): array
    {
        return match ($this) {
            self::PricingRegister, self::PricingRenew, self::PricingTransfer => ['domain' => self::PRICE_CHECK_DOMAINS[$this->value]],
            self::Credits, self::Tlds => [],
        };
    }
}
