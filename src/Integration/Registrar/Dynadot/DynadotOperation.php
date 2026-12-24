<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Dynadot;

use PaxofiCloud\Application\Registrar\RegistrarAction;

/**
 * Every Dynadot call this adapter may make, with its method, path and the
 * registrar action it performs. A request can only be built from one of
 * these, so a write can never go out under a read's name (DR-4). A path with
 * `{domain}` is filled only with a name RegistrationRequest has checked
 * (THREAT-MODEL-PROVISIONING.md PV-85).
 */
enum DynadotOperation: string
{
    case TldPrice = 'get_tld_price';
    case Search = 'search';
    case Register = 'register';
    case DomainInfo = 'domain_info';
    case Privacy = 'set_privacy';
    case Renew = 'renew';
    case NameServers = 'set_nameserver';

    /** @return array{string, string, RegistrarAction} */
    public function spec(): array
    {
        return match ($this) {
            self::TldPrice => ['GET', '/domains/get_tld_price', RegistrarAction::PriceList],
            // PV-379: is the name free; buys nothing.
            self::Search => ['GET', '/domains/{domain}/search', RegistrarAction::Availability],
            self::Register => ['POST', '/domains/{domain}/register', RegistrarAction::Register],
            self::DomainInfo => ['GET', '/domains/{domain}', RegistrarAction::DomainDetails],
            // PV-128: a write, so the guard checks it first.
            self::Privacy => ['PUT', '/domains/{domain}/privacy', RegistrarAction::Privacy],
            // PV-187: a write, so the guard checks it first.
            self::Renew => ['POST', '/domains/{domain}/renew', RegistrarAction::Renew],
            // PV-204: a write, so the guard checks it first.
            self::NameServers => ['PUT', '/domains/{domain}/nameservers', RegistrarAction::NameServers],
        };
    }

    public function needsDomain(): bool
    {
        return str_contains($this->spec()[1], '{domain}');
    }
}
