<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\Transfers;

/** A transfer whose check with Paystack is due (THREAT-MODEL-PAYMENTS.md BT-10). */
final readonly class TransferToCheck
{
    public function __construct(
        public string $id,
        public string $reference,
        public int $checks,
        public \DateTimeImmutable $receivedAt,
    ) {
    }
}
