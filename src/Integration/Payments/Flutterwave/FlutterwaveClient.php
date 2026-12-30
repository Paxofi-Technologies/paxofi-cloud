<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Payments\Flutterwave;

use PaxofiCloud\Application\Contracts\PaymentGateway;
use PaxofiCloud\Application\Payments\CheckoutRequest;
use PaxofiCloud\Application\Payments\GatewayRefund;
use PaxofiCloud\Application\Payments\GatewayRefundStatus;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\HostedCheckout;
use PaxofiCloud\Application\Payments\ListedPayment;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\RefundPayout;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\DecimalAmount;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\GatewayMode;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Integration\Payments\GatewayCredential;
use PaxofiCloud\Integration\Payments\GatewayResponses;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredentialSource;

/**
 * Flutterwave v3 adapter (THREAT-MODEL-PAYMENTS.md §2, PY-1, PY-4). Our own
 * client over the allow-listed ProviderHttpClient; no SDK.
 *
 * Flutterwave amounts are major units; they are converted with string
 * arithmetic only (DecimalAmount). Its webhooks carry no body signature: the
 * `verif-hash` header must equal the secret hash staff set in the dashboard,
 * compared in constant time. That makes verify-by-reference the only proof
 * of payment (PY-7), as for Paystack.
 *
 * Refunds (PY-27, PY-28): `POST /transactions/{id}/refund` with the amount
 * as exact decimal text and our refund ID in `comments`; `GET /refunds/{id}`
 * follows it. Refund answers carry no currency, so the payout's currency is
 * used. There is no documented lookup by transaction (R-11).
 */
final readonly class FlutterwaveClient implements PaymentGateway
{
    public const string BASE_URL = 'https://api.flutterwave.com/v3';
    /** PY-6, PT-38: the only checkout host accepted with live keys. */
    public const array LIVE_CHECKOUT_HOSTS = ['checkout.flutterwave.com'];
    /** PY-6, PT-38: test keys only; `checkout-v2.dev-flutterwave.com` seen on staging 2026-12-08. Anything else fails closed. */
    public const array TEST_CHECKOUT_HOSTS = ['checkout.flutterwave.com', 'checkout-testing.flutterwave.com', 'checkout-v2.dev-flutterwave.com'];

    public function __construct(
        private ProviderTransport $transport,
        private ProviderCredentialSource $credentials,
        private string $credentialId,
        private GatewayMode $mode,
    ) {
    }

    public static function endpoint(): ProviderEndpoint
    {
        return new ProviderEndpoint(self::BASE_URL);
    }

    public function gateway(): Gateway
    {
        return Gateway::Flutterwave;
    }

    public function initialise(CheckoutRequest $request): HostedCheckout
    {
        $response = $this->send(ProviderRequest::post('/payments', [
            'tx_ref' => $request->reference->value,
            'amount' => DecimalAmount::toText($request->amount),
            'currency' => $request->amount->currency->value,
            'redirect_url' => $request->callbackUrl,
            'customer' => ['email' => $request->email],
            'customizations' => ['title' => 'PaxofiCloud', 'description' => (str_starts_with($request->invoiceNumber, 'PXT-') ? 'Top-up ' : 'Invoice ') . $request->invoiceNumber],
            'meta' => ['invoice' => $request->invoiceNumber],
        ]));
        GatewayResponses::failIfUnusable($response->status);
        $document = GatewayResponses::document($response->body);
        if ($response->status >= 300 || ($document['status'] ?? null) !== 'success') {
            throw new GatewayUnavailable('rejected');
        }
        $data = $document['data'] ?? null;

        return new HostedCheckout($request->reference, GatewayResponses::checkoutUrl(is_array($data) ? ($data['link'] ?? null) : null, $this->mode === GatewayMode::Live ? self::LIVE_CHECKOUT_HOSTS : self::TEST_CHECKOUT_HOSTS));
    }

    public function verify(PaymentReference $reference): GatewayVerification
    {
        $response = $this->send(ProviderRequest::get('/transactions/verify_by_reference', ['tx_ref' => $reference->value]));
        GatewayResponses::failIfUnusable($response->status);
        if ($response->status === 400 || $response->status === 404) {
            return new GatewayVerification($reference, PaymentOutcome::NotFound);
        }
        if ($response->status >= 300) {
            throw new GatewayUnavailable('provider_error');
        }
        $document = GatewayResponses::document($response->body);
        $data = $document['data'] ?? null;
        if (($document['status'] ?? null) !== 'success' || !is_array($data) || ($data['tx_ref'] ?? null) !== $reference->value) {
            throw new GatewayUnavailable('malformed');
        }

        $status = $data['status'] ?? null;
        $outcome = match ($status) {
            'successful' => PaymentOutcome::Succeeded,
            'failed', 'cancelled' => PaymentOutcome::Failed,
            default => PaymentOutcome::Pending,
        };
        $currency = is_string($data['currency'] ?? null) ? Currency::tryFrom($data['currency']) : null;
        $amount = $currency === null ? null : self::amount($data['amount'] ?? null, $currency);
        $id = GatewayResponses::transactionId($data['id'] ?? null);
        if ($outcome === PaymentOutcome::Succeeded && ($amount === null || $id === null)) {
            throw new GatewayUnavailable('malformed');
        }

        return new GatewayVerification(
            $reference,
            $outcome,
            $amount,
            $id,
            GatewayResponses::timestamp($data['created_at'] ?? null),
            $currency === null ? null : self::amount($data['app_fee'] ?? null, $currency),
        );
    }

    public function refund(RefundPayout $payout): GatewayRefund
    {
        $response = $this->send(ProviderRequest::post('/transactions/' . $payout->gatewayTransactionId . '/refund', [
            'amount' => DecimalAmount::toText($payout->amount),
            'comments' => $payout->note(),
        ]));
        GatewayResponses::failIfUnusable($response->status);
        if ($response->status >= 400) {
            // A 4xx other than 401/403/429 (handled above) means Flutterwave created no refund.
            throw GatewayResponses::refundRefusal($response->status, $response->body);
        }
        $document = GatewayResponses::document($response->body);
        $data = $document['data'] ?? null;
        if ($response->status >= 300 || ($document['status'] ?? null) !== 'success' || !is_array($data)) {
            throw new GatewayUnavailable('malformed');
        }

        return self::refundFrom($data, $payout->amount->currency);
    }

    public function refundStatus(string $gatewayRefundId, Currency $currency): GatewayRefund
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $gatewayRefundId) !== 1) {
            throw new \InvalidArgumentException('Gateway refund IDs are numeric.');
        }
        $response = $this->send(ProviderRequest::get('/refunds/' . $gatewayRefundId));
        GatewayResponses::failIfUnusable($response->status);
        if ($response->status >= 300) {
            throw new GatewayUnavailable('rejected');
        }
        $document = GatewayResponses::document($response->body);
        $data = $document['data'] ?? null;
        if (($document['status'] ?? null) !== 'success' || !is_array($data)) {
            throw new GatewayUnavailable('malformed');
        }
        $refund = self::refundFrom($data, $currency);
        if ($refund->gatewayRefundId !== $gatewayRefundId) {
            throw new GatewayUnavailable('malformed');
        }

        return $refund;
    }

    /** No documented lookup of refunds by transaction (R-11). */
    public function refundsFor(string $gatewayTransactionId, Currency $currency): ?array
    {
        return null;
    }

    public function successfulPayments(\DateTimeImmutable $from, \DateTimeImmutable $to, int $page): array
    {
        // Whole days in a time zone the documentation does not name, so a day is added on either side.
        $response = $this->send(ProviderRequest::get('/transactions', [
            'from' => $from->modify('-1 day')->format('Y-m-d'),
            'to' => $to->modify('+1 day')->format('Y-m-d'),
            'status' => 'successful',
            'page' => $page,
        ]));
        GatewayResponses::failIfUnusable($response->status);
        if ($response->status >= 300) {
            throw new GatewayUnavailable('rejected');
        }
        $document = GatewayResponses::document($response->body);
        if (($document['status'] ?? null) !== 'success') {
            throw new GatewayUnavailable('malformed');
        }
        $payments = [];
        foreach (GatewayResponses::list($document) as $item) {
            $id = GatewayResponses::transactionId($item['id'] ?? null);
            $currency = is_string($item['currency'] ?? null) ? Currency::tryFrom($item['currency']) : null;
            $amount = $currency === null ? null : self::amount($item['amount'] ?? null, $currency);
            if ($id === null || ($item['status'] ?? null) !== 'successful' || ($currency !== null && $amount === null)) {
                throw new GatewayUnavailable('malformed');
            }
            $payments[] = new ListedPayment($id, GatewayResponses::reference($item['tx_ref'] ?? null), $amount);
        }

        return $payments;
    }

    /**
     * Reads only the refund's ID, status, transaction, amount and our
     * comment (PT-54). Flutterwave has used both snake_case and PascalCase
     * names for these fields, so both are read.
     *
     * @param array<array-key, mixed> $data
     */
    private static function refundFrom(array $data, Currency $currency): GatewayRefund
    {
        $id = GatewayResponses::transactionId($data['id'] ?? null);
        if ($id === null) {
            throw new GatewayUnavailable('malformed');
        }
        $note = $data['comments'] ?? null;

        return new GatewayRefund(
            $id,
            match (is_string($data['status'] ?? null) ? strtolower($data['status']) : null) {
                'completed', 'successful' => GatewayRefundStatus::Completed,
                'failed' => GatewayRefundStatus::Failed,
                default => GatewayRefundStatus::Pending,
            },
            GatewayResponses::transactionId($data['tx_id'] ?? $data['TransactionId'] ?? null),
            self::amount($data['amount_refunded'] ?? $data['AmountRefunded'] ?? null, $currency),
            is_string($note) && strlen($note) <= 200 ? $note : null,
        );
    }

    private function send(ProviderRequest $request): ProviderResponse
    {
        $credential = $this->credential();
        try {
            return $this->transport->send(self::BASE_URL, $request, $credential->bearer());
        } catch (TransportFailure) {
            throw new GatewayUnavailable('transport');
        }
    }

    private function credential(): GatewayCredential
    {
        try {
            $stored = $this->credentials->load($this->credentialId);
        } catch (\RuntimeException) {
            throw new GatewayUnavailable('credential_missing');
        }

        return GatewayCredential::from(Gateway::Flutterwave, $stored, $this->mode);
    }

    private static function amount(mixed $value, Currency $currency): ?Money
    {
        if (!is_string($value)) {
            return null;
        }
        try {
            return DecimalAmount::toMinor($value, $currency);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
