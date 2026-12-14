<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Renewal;

use PaxofiCloud\Domain\Money\Currency;

/** A paid renewal line and the domain it names, as the handler reads them (PV-144). */
final readonly class RenewalLine
{
    public function __construct(
        public string $orderId,
        public int $lineNo,
        public string $accountId,
        public string $lineDomain,
        public string $lineRegistrar,
        public int $years,
        public int $priceMinor,
        public Currency $currency,
        public string $domainId,
        public string $domainAccountId,
        public string $domainName,
        public string $domainRegistrar,
        public bool $simulated,
        /** The domain's expiry before this line's renewal (PV-145). */
        public \DateTimeImmutable $expiresBefore,
        /** A renewal for this line is already recorded (PV-146). */
        public bool $recorded,
    ) {
    }
}
