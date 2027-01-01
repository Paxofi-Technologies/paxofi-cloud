<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\ManualCredits;

use PaxofiCloud\Domain\Money\Money;

/** A member's request to add money paid by hand into a Paxofi bank account to a customer's credit (THREAT-MODEL-PAYMENTS.md MC-1, MC-4); already checked. */
final readonly class NewManualCredit
{
    public function __construct(
        public string $id,
        public string $accountId,
        public Money $amount,
        public \DateTimeImmutable $receivedOn,
        public string $bankReference,
        public string $senderName,
        public string $receivingLast4,
        public string $note,
        public string $requestedBy,
        public \DateTimeImmutable $requestedAt,
    ) {
    }
}
