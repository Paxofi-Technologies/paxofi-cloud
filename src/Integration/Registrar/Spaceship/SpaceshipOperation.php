<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Registrar\RegistrarAction;

/**
 * Every Spaceship call this adapter may make, with its method, path and the
 * registrar action it performs. A request can only be built from one of
 * these, so a write can never go out under a read's name (DR-4). A
 * path with `{domain}` is filled only with a name RegistrationRequest has
 * checked (THREAT-MODEL-PROVISIONING.md PV-93).
 */
enum SpaceshipOperation: string
{
    case DomainPricing = 'domain_pricing';
    case DomainAvailable = 'domain_available';
    case ContactSave = 'contact_save';
    case DomainCreate = 'domain_create';
    case DomainInfo = 'domain_info';
    case TldPricing = 'tld_pricing';
    case PrivacyPreference = 'privacy_preference';
    case DomainRenew = 'domain_renew';
    case DomainNameservers = 'domain_nameservers';
    case DomainsList = 'domains_list';
    case ContactInfo = 'contact_info';
    case DomainAutoRenew = 'domain_auto_renew';

    /** @return array{string, string, RegistrarAction} */
    public function spec(): array
    {
        return match ($this) {
            self::DomainPricing => ['GET', '/domains/{domain}/pricing', RegistrarAction::Availability],
            // THREAT-MODEL-PROVISIONING.md PV-379: is the name free; buys nothing.
            self::DomainAvailable => ['GET', '/domains/{domain}/available', RegistrarAction::Availability],
            self::ContactSave => ['PUT', '/contacts', RegistrarAction::Contacts],
            self::DomainCreate => ['POST', '/domains/{domain}', RegistrarAction::Register],
            self::DomainInfo => ['GET', '/domains/{domain}', RegistrarAction::DomainDetails],
            // THREAT-MODEL-DOMAIN-PRICING.md SP-8.
            self::TldPricing => ['GET', '/tlds/pricing', RegistrarAction::PriceList],
            // THREAT-MODEL-PROVISIONING.md PV-120: a write, so the guard checks it first.
            self::PrivacyPreference => ['PUT', '/domains/{domain}/privacy/preference', RegistrarAction::Privacy],
            // THREAT-MODEL-PROVISIONING.md PV-179: a write, so the guard checks it first.
            self::DomainRenew => ['POST', '/domains/{domain}/renew', RegistrarAction::Renew],
            // THREAT-MODEL-PROVISIONING.md PV-206: a write, so the guard checks it first.
            self::DomainNameservers => ['PUT', '/domains/{domain}/nameservers', RegistrarAction::NameServers],
            // THREAT-MODEL-EXISTING-DOMAINS.md ED-1, ED-6: reads.
            self::DomainsList => ['GET', '/domains', RegistrarAction::DomainDetails],
            self::ContactInfo => ['GET', '/contacts/{contact}', RegistrarAction::DomainDetails],
            // THREAT-MODEL-EXISTING-DOMAINS.md ED-25: a write, so the guard checks it first.
            self::DomainAutoRenew => ['PUT', '/domains/{domain}/autorenew', RegistrarAction::RenewalSetting],
        };
    }

    public function needsDomain(): bool
    {
        return str_contains($this->spec()[1], '{domain}');
    }
}
