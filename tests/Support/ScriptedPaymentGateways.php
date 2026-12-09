<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\PaymentGateway;
use PaxofiCloud\Application\Contracts\PaymentGateways;
use PaxofiCloud\Application\Payments\CheckoutRequest;
use PaxofiCloud\Application\Payments\GatewayRefund;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\HostedCheckout;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\RefundPayout;
use PaxofiCloud\Application\Payments\WebhookHint;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;

/**
 * Gateways whose initialise(), verify() and webhookHint() answer from a script: a result to
 * return, or a Throwable to throw. Every call is recorded so tests can check
 * what was sent.
 */
final class ScriptedPaymentGateways implements PaymentGateways
{
    /** @var list<array{gateway: Gateway, request: CheckoutRequest}> */
    public array $requests = [];
    /** @var \Closure(CheckoutRequest): (HostedCheckout|\Throwable)|null */
    public ?\Closure $answer = null;
    /** @var list<PaymentReference> references passed to verify() */
    public array $verified = [];
    /** @var \Closure(PaymentReference): (GatewayVerification|\Throwable)|null */
    public ?\Closure $verifyAnswer = null;
    /** @var \Closure(string, array<string, string>): (WebhookHint|RefundHint|\Throwable|null)|null */
    public ?\Closure $webhookAnswer = null;
    /** @var list<RefundPayout> payouts passed to refund() */
    public array $refunds = [];
    /** @var \Closure(RefundPayout): (GatewayRefund|\Throwable)|null */
    public ?\Closure $refundAnswer = null;
    /** @var list<string> gateway refund IDs passed to refundStatus() */
    public array $statusChecks = [];
    /** @var \Closure(string): (GatewayRefund|\Throwable)|null */
    public ?\Closure $refundStatusAnswer = null;
    /** @var \Closure(string): (list<GatewayRefund>|\Throwable|null)|null */
    public ?\Closure $refundsForAnswer = null;

    public function for(Gateway $gateway): PaymentGateway
    {
        return new class ($gateway, $this) implements PaymentGateway {
            public function __construct(private Gateway $gateway, private ScriptedPaymentGateways $script)
            {
            }

            public function gateway(): Gateway
            {
                return $this->gateway;
            }

            public function initialise(CheckoutRequest $request): HostedCheckout
            {
                $this->script->requests[] = ['gateway' => $this->gateway, 'request' => $request];
                $answer = $this->script->answer !== null
                    ? ($this->script->answer)($request)
                    : new HostedCheckout($request->reference, 'https://checkout.paystack.com/test-page');
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            }

            public function verify(PaymentReference $reference): GatewayVerification
            {
                $this->script->verified[] = $reference;
                $answer = $this->script->verifyAnswer !== null
                    ? ($this->script->verifyAnswer)($reference)
                    : new GatewayVerification($reference, PaymentOutcome::Pending);
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            }

            public function webhookHint(string $rawBody, array $headers): WebhookHint|RefundHint|null
            {
                $answer = $this->script->webhookAnswer !== null ? ($this->script->webhookAnswer)($rawBody, $headers) : null;
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            }

            public function refund(RefundPayout $payout): GatewayRefund
            {
                $this->script->refunds[] = $payout;
                $answer = $this->script->refundAnswer !== null
                    ? ($this->script->refundAnswer)($payout)
                    : throw new \LogicException('No refund answer scripted.');
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            }

            public function refundStatus(string $gatewayRefundId, Currency $currency): GatewayRefund
            {
                $this->script->statusChecks[] = $gatewayRefundId;
                $answer = $this->script->refundStatusAnswer !== null
                    ? ($this->script->refundStatusAnswer)($gatewayRefundId)
                    : throw new \LogicException('No refund status scripted.');
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            }

            public function refundsFor(string $gatewayTransactionId, Currency $currency): ?array
            {
                $answer = $this->script->refundsForAnswer !== null ? ($this->script->refundsForAnswer)($gatewayTransactionId) : null;
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            }
        };
    }
}
