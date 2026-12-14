<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

/** What a registrar adapter needs to register one domain (PV-17, PV-18). */
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

final readonly class RegistrationRequest
{
    /** @param list<string> $nameServers empty = the registrar's own default */
    public function __construct(
        public string $domain,
        public int $years,
        public Registrant $registrant,
        public array $nameServers,
        /** PV-102, PV-106: private by default; public only when the customer consented at checkout. */
        public WhoisPrivacy $privacy = WhoisPrivacy::Private,
    ) {
        if (!DomainNames::isValid($domain)) {
            throw new \InvalidArgumentException('Not a domain name.');
        }
        if ($years < 1 || $years > 10) {
            throw new \InvalidArgumentException('Registration period must be 1 to 10 years.');
        }
    }
}
