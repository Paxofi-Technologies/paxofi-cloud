<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Checkout;

/** One locked order line (CD-24, ORD-002): price, tax, renewal price and the cost basis at placement. */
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
    ) {
        if (($privacy === WhoisPrivacy::Public) !== ($publicConsentAt !== null)) {
            throw new \InvalidArgumentException('A public line needs the consent time, and only a public line has one.');
        }
    }

    public function totalMinor(): int
    {
        return $this->priceMinor + $this->taxMinor;
    }
}
