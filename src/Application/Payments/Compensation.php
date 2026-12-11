<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

/**
 * The result of compensating one order (PV-33 to PV-38). A `requested`
 * result carries the refund; `needs_staff` carries one of the codes below.
 */
final readonly class Compensation
{
    /** PV-35: no settled payment paid the invoice. */
    public const string NO_PAYMENT = 'no_payment';
    /** PV-35: more than one payment paid the invoice. */
    public const string SEVERAL_PAYMENTS = 'several_payments';
    /** PV-35: the payment was not in the invoice's currency. */
    public const string CURRENCY_MISMATCH = 'currency_mismatch';
    /** PV-35: the payment already has a refund that counts. */
    public const string REFUND_EXISTS = 'refund_exists';
    /** PY-22: the amount does not fit what is still refundable. */
    public const string NOT_REFUNDABLE = 'not_refundable';

    public function __construct(
        public string $orderId,
        public string $accountId,
        public CompensationOutcome $outcome,
        public ?string $code = null,
        public ?RefundOutcome $refund = null,
        /** True when the row was written now; false when another run already had. */
        public bool $created = true,
    ) {
    }
}
