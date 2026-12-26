<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Money\Money;

/** An unpaid renewal invoice that may be paid from account credit today (THREAT-MODEL-HOSTING.md HO-46). */
final readonly class HostingCreditCandidate
{
    public function __construct(
        public string $serviceId,
        public string $accountId,
        public string $domain,
        public string $planName,
        public \DateTimeImmutable $termEnd,
        public string $orderId,
        public string $invoiceNumber,
        public Money $total,
        /** Who turned it on. */
        public string $actorId,
        public bool $actorActive,
        public ?string $ownerEmail,
        public string $ownerName,
    ) {
    }
}
