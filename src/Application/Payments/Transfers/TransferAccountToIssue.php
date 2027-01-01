<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\Transfers;

/** A requested transfer account claimed by the payments worker (THREAT-MODEL-PAYMENTS.md BT-4), with what Paystack is given. */
final readonly class TransferAccountToIssue
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $requestedBy,
        public int $tries,
        /** Null when the member, the billing details or the currency no longer allow it. */
        public ?TransferAccountRequest $request,
        public ?string $refusal = null,
    ) {
    }
}
