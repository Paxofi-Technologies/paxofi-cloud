<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\ManualCredits;

use PaxofiCloud\Domain\Money\Money;

/** What a step on a manual credit touched, for the audit record and the emails (THREAT-MODEL-PAYMENTS.md MC-10, MC-11). */
final readonly class ManualCreditChange
{
    public function __construct(
        public string $id,
        public string $number,
        public string $accountId,
        public Money $amount,
        public \DateTimeImmutable $receivedOn,
    ) {
    }
}
