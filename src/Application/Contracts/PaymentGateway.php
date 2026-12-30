<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\CheckoutRequest;
use PaxofiCloud\Application\Payments\GatewayRefund;
use PaxofiCloud\Application\Payments\GatewayRefundRefused;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\HostedCheckout;
use PaxofiCloud\Application\Payments\ListedPayment;
use PaxofiCloud\Application\Payments\RefundPayout;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;

/**
 * One payment gateway (PAY-001, THREAT-MODEL-PAYMENTS.md PY-1). Billing code
 * talks only to this port; adapters are our own, with no gateway SDK.
 *
 * Only verify() decides whether money arrived (PY-7): a webhook is a hint
 * that names a reference to verify, nothing more.
 */
interface PaymentGateway
{
    public function gateway(): Gateway;

    /**
     * Starts a hosted checkout for one attempt. Card details are entered on
     * the gateway's page, never ours (PCI DSS SAQ-A).
     *
     * @throws GatewayUnavailable
     */
    public function initialise(CheckoutRequest $request): HostedCheckout;

    /** @throws GatewayUnavailable */
    public function verify(PaymentReference $reference): GatewayVerification;

    /**
     * Asks the gateway once to refund part or all of the payout's
     * transaction (PY-27). Called only after `submitted` is committed and
     * never repeated by the caller for the same refund.
     *
     * @throws GatewayRefundRefused a definite no: no refund was created
     * @throws GatewayUnavailable the answer is unknown; the refund may exist
     */
    public function refund(RefundPayout $payout): GatewayRefund;

    /** @throws GatewayUnavailable */
    public function refundStatus(string $gatewayRefundId, Currency $currency): GatewayRefund;

    /**
     * The refunds the gateway holds for one transaction, to find a refund
     * whose submission answer was lost (PY-28). Null when the gateway offers
     * no such lookup.
     *
     * @return list<GatewayRefund>|null
     * @throws GatewayUnavailable
     */
    public function refundsFor(string $gatewayTransactionId, Currency $currency): ?array;

    /**
     * One page of the payments that succeeded at the gateway, for the nightly
     * comparison (THREAT-MODEL-RECONCILIATION.md RC-2). It may begin a little
     * before $from. An empty page is the end of the list.
     *
     * @param int $page from 1
     * @return list<ListedPayment>
     * @throws GatewayUnavailable
     */
    public function successfulPayments(\DateTimeImmutable $from, \DateTimeImmutable $to, int $page): array;
}
