<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\Transfers;

/** The payments worker's bank transfer step (THREAT-MODEL-PAYMENTS.md BT-4, BT-5): account numbers asked for, then transfers to check. */
final readonly class BankTransferWork
{
    public function __construct(private TransferAccountIssuer $issuer, private BankTransferReceipts $receipts)
    {
    }

    /** @return int accounts and transfers handled */
    public function runOnce(): int
    {
        return $this->issuer->runOnce() + $this->receipts->runOnce();
    }
}
