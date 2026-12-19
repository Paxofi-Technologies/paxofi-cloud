<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Checkout;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/**
 * One locked order line (CD-24, ORD-002): price, tax, renewal price and the
 * cost basis at placement; a registration, a renewal (with `renewsDomainId`,
 * PV-141) or a transfer in (with `sealedAuthCode`, PV-260, PV-261).
 */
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
        /** PV-261: set only on a transfer-in line: its transfer code, already sealed to the provider worker's key. */
        public ?string $sealedAuthCode = null,
    ) {
        if (($privacy === WhoisPrivacy::Public) !== ($publicConsentAt !== null)) {
            throw new \InvalidArgumentException('A public line needs the consent time, and only a public line has one.');
        }
        if ($renewsDomainId !== null && (preg_match('/^[a-f0-9]{32}$/', $renewsDomainId) !== 1 || $privacy !== WhoisPrivacy::Private)) {
            throw new \InvalidArgumentException('A renewal line names a domain id and makes no privacy choice.');
        }
        if ($sealedAuthCode !== null && ($renewsDomainId !== null || preg_match('/^[A-Za-z0-9_-]{40,600}$/', $sealedAuthCode) !== 1)) {
            throw new \InvalidArgumentException('A transfer line carries a sealed code and is not a renewal.');
        }
    }

    public function kind(): string
    {
        return match (true) {
            $this->renewsDomainId !== null => 'domain_renew',
            $this->sealedAuthCode !== null => 'domain_transfer_in',
            default => 'domain_register',
        };
    }

    /** The invoice line text. */
    public function description(): string
    {
        return match ($this->kind()) {
            'domain_renew' => 'Domain renewal: ' . $this->domain . ' (1 year)',
            'domain_transfer_in' => 'Domain transfer: ' . $this->domain . ' (includes 1 year)',
            default => 'Domain registration: ' . $this->domain . ' (1 year)',
        };
    }

    public function totalMinor(): int
    {
        return $this->priceMinor + $this->taxMinor;
    }
}
