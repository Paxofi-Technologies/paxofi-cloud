<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Checkout;

/** One locked order line (CD-24, ORD-002): price, tax, renewal price and the cost basis at placement; a registration or, with `renewsDomainId`, a renewal (PV-141). */
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

final readonly class NewOrderLine
{
    public function __construct(
        public string $domain,
        public int $priceMinor,
        public int $taxMinor,
        public int $renewalPriceMinor,
        public string $registrar,
        public int $costMinor,
        public string $costCurrency,
        public string $fxSetId,
        /** PV-102: private by default. */
        public WhoisPrivacy $privacy = WhoisPrivacy::Private,
        /** PV-103: when the customer agreed to publication; set exactly when the line is public. */
        public ?\DateTimeImmutable $publicConsentAt = null,
        /** PV-141: set only on a renewal line, naming the domain it renews; its privacy is not changed. */
        public ?string $renewsDomainId = null,
    ) {
        if (($privacy === WhoisPrivacy::Public) !== ($publicConsentAt !== null)) {
            throw new \InvalidArgumentException('A public line needs the consent time, and only a public line has one.');
        }
        if ($renewsDomainId !== null && (preg_match('/^[a-f0-9]{32}$/', $renewsDomainId) !== 1 || $privacy !== WhoisPrivacy::Private)) {
            throw new \InvalidArgumentException('A renewal line names a domain id and makes no privacy choice.');
        }
    }

    public function kind(): string
    {
        return $this->renewsDomainId === null ? 'domain_register' : 'domain_renew';
    }

    /** The invoice line text. */
    public function description(): string
    {
        return ($this->renewsDomainId === null ? 'Domain registration: ' : 'Domain renewal: ') . $this->domain . ' (1 year)';
    }

    public function totalMinor(): int
    {
        return $this->priceMinor + $this->taxMinor;
    }
}
