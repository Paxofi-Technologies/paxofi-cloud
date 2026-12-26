<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\RefundOutcome;
use PaxofiCloud\Application\Payments\RefundRefused;

/** Books what a smaller hosting plan gives back, as account credit with a credit note (THREAT-MODEL-PAYMENTS.md RC-6). */
interface PlanChangeCredits
{
    /**
     * Safe to repeat with the same refund ID. Over the four-eyes limit it
     * waits for staff to approve it.
     *
     * @throws RefundRefused when the invoice cannot give this much back
     */
    public function creditPlanChange(string $refundId, string $invoiceId, int $amountMinor, \DateTimeImmutable $now): RefundOutcome;
}
