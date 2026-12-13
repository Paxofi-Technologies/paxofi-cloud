<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Registrar\RegistrarAction;

/**
 * Every Spaceship call this adapter may make, with its method, path and the
 * registrar action it performs. A request can only be built from one of
 * these, so a write can never go out under a read's name (DR-4, SP-T4). A
 * path with `{domain}` is filled only with a name RegistrationRequest has
 * checked (THREAT-MODEL-PROVISIONING.md PV-93).
 */
enum SpaceshipOperation: string
{
    case Availability = 'domains_available';
    case DomainPricing = 'domain_pricing';
    case ContactSave = 'contact_save';
    case DomainCreate = 'domain_create';
    case DomainInfo = 'domain_info';
    case TldPricing = 'tld_pricing';

    /** @return array{string, string, RegistrarAction} */
    public function spec(): array
    {
        return match ($this) {
            self::Availability => ['POST', '/domains/available', RegistrarAction::Availability],
            self::DomainPricing => ['GET', '/domains/{domain}/pricing', RegistrarAction::Availability],
            self::ContactSave => ['PUT', '/contacts', RegistrarAction::Contacts],
            self::DomainCreate => ['POST', '/domains/{domain}', RegistrarAction::Register],
            self::DomainInfo => ['GET', '/domains/{domain}', RegistrarAction::DomainDetails],
            // THREAT-MODEL-DOMAIN-PRICING.md SP-8.
            self::TldPricing => ['GET', '/tlds/pricing', RegistrarAction::PriceList],
        };
    }

    public function needsDomain(): bool
    {
        return str_contains($this->spec()[1], '{domain}');
    }
}
