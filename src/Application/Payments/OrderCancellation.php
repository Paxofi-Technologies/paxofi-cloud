<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\BillingStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\InvoiceExpiryStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Domain\Identity\CustomerPermission;

/**
 * The customer cancels an unpaid order (THREAT-MODEL-PAYMENTS.md PY-16,
 * PT-23, PT-24; CRT-006, ORD-006). Only the account's owner may cancel. As
 * with expiry, "verify first" is met by waiting: while any payment attempt
 * for the invoice is open the cancel is refused, so a payment on its way is
 * never thrown away. The invoice is cancelled, the order becomes cancelled
 * and the issue entry is reversed in one transaction; money that still
 * arrives later becomes customer credit (PY-12).
 */
final readonly class OrderCancellation
{
    public const int CANCELS_PER_HOUR = 10;

    public function __construct(
        private InvoiceExpiryStore $invoices,
        private BillingStore $billing,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
    }

    /** @throws PaymentRefused NOT_OWNER, TOO_MANY, ORDER_NOT_FOUND, PAYMENT_IN_PROGRESS or NOT_CANCELLABLE */
    public function cancel(string $identityId, string $accountId, string $orderId, ClientContext $client): void
    {
        if (!$this->billing->may($identityId, $accountId, CustomerPermission::OrdersCancel)) {
            throw new PaymentRefused(PaymentRefused::NOT_OWNER);
        }
        $retry = $this->limiter->hit('orders:cancel:' . hash('sha256', $accountId), self::CANCELS_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new PaymentRefused(PaymentRefused::TOO_MANY, $retry);
        }
        $result = $this->invoices->cancel($accountId, $orderId, $this->clock->now(), keepRenewals: true);
        if ($result === 'not_found') {
            throw new PaymentRefused(PaymentRefused::ORDER_NOT_FOUND);
        }
        if ($result !== 'cancelled') {
            $this->audit->record(AuditEventType::ORDER_CANCEL_REFUSED, AuditEvent::FAILURE, $client, $identityId, $accountId, [
                'order' => $orderId,
                'reason' => $result,
            ]);
            throw new PaymentRefused($result === 'payment_in_progress' ? PaymentRefused::PAYMENT_IN_PROGRESS : PaymentRefused::NOT_CANCELLABLE);
        }
        $this->audit->record(AuditEventType::ORDER_CANCELLED, AuditEvent::SUCCESS, $client, $identityId, $accountId, ['order' => $orderId]);
    }
}
