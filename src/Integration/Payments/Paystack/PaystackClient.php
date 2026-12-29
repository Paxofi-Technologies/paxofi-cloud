<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Payments\Paystack;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\PaymentGateway;
use PaxofiCloud\Application\Payments\CheckoutRequest;
use PaxofiCloud\Application\Payments\GatewayRefund;
use PaxofiCloud\Application\Payments\GatewayRefundStatus;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\HostedCheckout;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\RefundPayout;
use PaxofiCloud\Application\Payments\WebhookHint;
use PaxofiCloud\Application\Payments\WebhookRejected;
use PaxofiCloud\Domain\Money\Currency;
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
 * Paystack adapter (THREAT-MODEL-PAYMENTS.md §2, PY-1, PY-4). Our own client
 * over the allow-listed ProviderHttpClient; no SDK.
 *
 * Paystack answers HTTP 200 for a failed charge, so only `data.status` decides
 * the outcome; amounts are integer subunits (kobo/cents). The live/test
 * `data.domain` in a verify answer must match this environment's mode, a
 * second check after the key-prefix guard. Webhooks carry `Paystack-Signature`
 * (RK-5), checked by PaystackSignature with the webhook signing secret.
 *
 * Refunds (PY-27, PY-28): `POST /refund` names the transaction by its ID,
 * amounts in subunits, our refund ID in `merchant_note`. Paystack refunds
 * move pending → processing → processed or failed (or needs-attention,
 * which we keep waiting on); only `processed` is final success.
 */
final readonly class PaystackClient implements PaymentGateway
{
    public const string BASE_URL = 'https://api.paystack.co';
    public const array CHECKOUT_HOSTS = ['checkout.paystack.com'];
    /** PY-30: refund events; each only brings a check of the payment's refunds forward. */
    public const array REFUND_EVENTS = ['refund.pending', 'refund.processing', 'refund.processed', 'refund.failed'];

    /** Paystack's fixed answer (403) when a restricted key lacks the permission a call needs. */
    private const string NOT_PERMITTED = 'restricted key is not permitted';

    public function __construct(
        private ProviderTransport $transport,
        private ProviderCredentialSource $credentials,
        private string $credentialId,
        private GatewayMode $mode,
        private Clock $clock,
    ) {
    }

    public static function endpoint(): ProviderEndpoint
    {
        return new ProviderEndpoint(self::BASE_URL);
    }

    public function gateway(): Gateway
    {
        return Gateway::Paystack;
    }

    public function initialise(CheckoutRequest $request): HostedCheckout
    {
        $minimum = Gateway::Paystack->minimum($request->amount->currency);
        if ($minimum !== null && $request->amount->compare($minimum) < 0) {
            throw new GatewayUnavailable('below_minimum');
        }
        $response = $this->send(ProviderRequest::post('/transaction/initialize', [
            'email' => $request->email,
            'amount' => (string) $request->amount->minorUnits,
            'currency' => $request->amount->currency->value,
            'reference' => $request->reference->value,
            'callback_url' => $request->callbackUrl,
            'metadata' => json_encode(['invoice' => $request->invoiceNumber], JSON_THROW_ON_ERROR),
        ]));
        GatewayResponses::failIfUnusable($response->status);
        $document = GatewayResponses::document($response->body);
        $data = $document['data'] ?? null;
        if ($response->status >= 300 || ($document['status'] ?? null) !== true) {
            throw new GatewayUnavailable('rejected');
        }
        if (!is_array($data) || ($data['reference'] ?? null) !== $request->reference->value) {
            throw new GatewayUnavailable('malformed');
        }

        return new HostedCheckout($request->reference, GatewayResponses::checkoutUrl($data['authorization_url'] ?? null, self::CHECKOUT_HOSTS));
    }

    public function verify(PaymentReference $reference): GatewayVerification
    {
        $response = $this->send(ProviderRequest::get('/transaction/verify/' . $reference->value));
        GatewayResponses::failIfUnusable($response->status);
        if ($response->status === 400 || $response->status === 404) {
            return new GatewayVerification($reference, PaymentOutcome::NotFound);
        }
        if ($response->status >= 300) {
            throw new GatewayUnavailable('provider_error');
        }
        $document = GatewayResponses::document($response->body);
        $data = $document['data'] ?? null;
        if (($document['status'] ?? null) !== true || !is_array($data) || ($data['reference'] ?? null) !== $reference->value) {
            throw new GatewayUnavailable('malformed');
        }
        if (($data['domain'] ?? null) !== $this->mode->value) {
            throw new GatewayUnavailable('key_mode_mismatch');
        }

        $status = $data['status'] ?? null;
        $outcome = match (true) {
            $status === 'success' => PaymentOutcome::Succeeded,
            $status === 'failed', $status === 'reversed' => PaymentOutcome::Failed,
            $status === 'abandoned' => PaymentOutcome::Abandoned,
            default => PaymentOutcome::Pending,
        };
        $currency = is_string($data['currency'] ?? null) ? Currency::tryFrom($data['currency']) : null;
        $amount = self::minor($data['amount'] ?? null);
        $id = GatewayResponses::transactionId($data['id'] ?? null);
        if ($outcome === PaymentOutcome::Succeeded && ($currency === null || $amount === null || $id === null)) {
            throw new GatewayUnavailable('malformed');
        }
        $fee = self::minor($data['fees'] ?? null);

        return new GatewayVerification(
            $reference,
            $outcome,
            $currency !== null && $amount !== null ? new Money($amount, $currency) : null,
            $id,
            GatewayResponses::timestamp($data['paid_at'] ?? null),
            $currency !== null && $fee !== null ? new Money($fee, $currency) : null,
        );
    }

    public function webhookHint(string $rawBody, array $headers): WebhookHint|RefundHint|null
    {
        if (strlen($rawBody) > GatewayResponses::MAX_BODY_BYTES) {
            throw new WebhookRejected('too_large');
        }
        $this->checkSignature($rawBody, $headers);
        try {
            $document = GatewayResponses::document($rawBody);
        } catch (GatewayUnavailable) {
            throw new WebhookRejected('malformed');
        }
        $event = $document['event'] ?? null;
        $data = $document['data'] ?? null;
        if (!is_array($data)) {
            return null;
        }
        if (in_array($event, self::REFUND_EVENTS, true)) {
            // PY-30: the refund names the original payment by our reference.
            $reference = is_string($data['transaction_reference'] ?? null) ? PaymentReference::tryFrom($data['transaction_reference']) : null;

            return $reference === null ? null : new RefundHint(Gateway::Paystack, $event, $reference, null);
        }
        if ($event !== 'charge.success' || !is_string($data['reference'] ?? null)) {
            return null;
        }
        $reference = PaymentReference::tryFrom($data['reference']);

        return $reference === null ? null : new WebhookHint(Gateway::Paystack, $reference, $event);
    }

    public function refund(RefundPayout $payout): GatewayRefund
    {
        $response = $this->send(ProviderRequest::post('/refund', [
            'transaction' => $payout->gatewayTransactionId,
            'amount' => (string) $payout->amount->minorUnits,
            'currency' => $payout->amount->currency->value,
            'merchant_note' => $payout->note(),
        ]));
        GatewayResponses::failIfUnusable($response->status);
        if ($response->status >= 400) {
            // A 4xx other than 401/403/429 (handled above) means Paystack created no refund.
            throw GatewayResponses::refundRefusal($response->status, $response->body);
        }
        $document = GatewayResponses::document($response->body);
        $data = $document['data'] ?? null;
        if ($response->status >= 300 || ($document['status'] ?? null) !== true || !is_array($data)) {
            throw new GatewayUnavailable('malformed');
        }

        return $this->refundFrom($data);
    }

    public function refundStatus(string $gatewayRefundId, Currency $currency): GatewayRefund
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $gatewayRefundId) !== 1) {
            throw new \InvalidArgumentException('Gateway refund IDs are numeric.');
        }
        $response = $this->send(ProviderRequest::get('/refund/' . $gatewayRefundId));
        GatewayResponses::failIfUnusable($response->status);
        if ($response->status >= 300) {
            throw new GatewayUnavailable('rejected');
        }
        $document = GatewayResponses::document($response->body);
        $data = $document['data'] ?? null;
        if (($document['status'] ?? null) !== true || !is_array($data)) {
            throw new GatewayUnavailable('malformed');
        }
        $refund = $this->refundFrom($data);
        if ($refund->gatewayRefundId !== $gatewayRefundId) {
            throw new GatewayUnavailable('malformed');
        }

        return $refund;
    }

    public function refundsFor(string $gatewayTransactionId, Currency $currency): array
    {
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $gatewayTransactionId) !== 1) {
            throw new \InvalidArgumentException('Gateway transaction IDs are numeric.');
        }
        $response = $this->send(ProviderRequest::get('/refund', ['transaction' => $gatewayTransactionId, 'currency' => $currency->value, 'perPage' => '50']));
        GatewayResponses::failIfUnusable($response->status);
        if ($response->status >= 300) {
            throw new GatewayUnavailable('rejected');
        }
        $document = GatewayResponses::document($response->body);
        $data = $document['data'] ?? null;
        if (($document['status'] ?? null) !== true || !is_array($data) || !array_is_list($data)) {
            throw new GatewayUnavailable('malformed');
        }
        $refunds = [];
        foreach ($data as $item) {
            if (!is_array($item)) {
                throw new GatewayUnavailable('malformed');
            }
            $refunds[] = $this->refundFrom($item);
        }

        return $refunds;
    }

    /**
     * Reads only the refund's ID, status, transaction, amount, currency and
     * our note (PT-54). A refund from the other key mode is refused (PY-4).
     *
     * @param array<array-key, mixed> $data
     */
    private function refundFrom(array $data): GatewayRefund
    {
        $id = GatewayResponses::transactionId($data['id'] ?? null);
        if ($id === null) {
            throw new GatewayUnavailable('malformed');
        }
        if (isset($data['domain']) && $data['domain'] !== $this->mode->value) {
            throw new GatewayUnavailable('key_mode_mismatch');
        }
        $transaction = $data['transaction'] ?? null;
        $transactionId = GatewayResponses::transactionId(is_array($transaction) ? ($transaction['id'] ?? null) : $transaction);
        $currency = is_string($data['currency'] ?? null) ? Currency::tryFrom($data['currency']) : null;
        $amount = self::minor($data['amount'] ?? null);
        $note = $data['merchant_note'] ?? null;

        return new GatewayRefund(
            $id,
            match ($data['status'] ?? null) {
                'processed' => GatewayRefundStatus::Completed,
                'failed' => GatewayRefundStatus::Failed,
                default => GatewayRefundStatus::Pending,
            },
            $transactionId,
            $currency !== null && $amount !== null ? new Money($amount, $currency) : null,
            is_string($note) && strlen($note) <= 200 ? $note : null,
        );
    }

    /**
     * RK-6: once a signing secret is stored only the new header counts, so a sender cannot pick the check without a time limit.
     *
     * @param array<string, string> $headers
     */
    private function checkSignature(string $rawBody, #[\SensitiveParameter] array $headers): void
    {
        $new = $headers['paystack-signature'] ?? '';
        $old = $headers['x-paystack-signature'] ?? '';
        if ($new === '' && $old === '') {
            throw new WebhookRejected('signature_missing');
        }
        $credential = $this->credential();
        $secret = $credential->signingSecret();
        if ($secret !== null) {
            if ($new === '') {
                throw new WebhookRejected('signature_missing');
            }
            PaystackSignature::check($rawBody, $new, $secret, $this->clock->now()->getTimestamp());

            return;
        }
        if ($old === '') {
            throw new WebhookRejected('signature_missing');
        }
        if (!hash_equals(hash_hmac('sha512', $rawBody, $credential->oldSigningKey()), strtolower($old))) {
            throw new WebhookRejected('signature_invalid');
        }
    }

    private function send(ProviderRequest $request): ProviderResponse
    {
        $credential = $this->credential();
        try {
            $response = $this->transport->send(self::BASE_URL, $request, $credential->bearer());
        } catch (TransportFailure) {
            throw new GatewayUnavailable('transport');
        }
        // RK-9: Paystack checks permissions before the request itself, so nothing was started.
        if ($response->status === 403 && str_contains($response->body, self::NOT_PERMITTED)) {
            throw new GatewayUnavailable('permission_missing');
        }

        return $response;
    }

    private function credential(): GatewayCredential
    {
        try {
            $stored = $this->credentials->load($this->credentialId);
        } catch (\RuntimeException) {
            throw new GatewayUnavailable('credential_missing');
        }

        return GatewayCredential::from(Gateway::Paystack, $stored, $this->mode);
    }

    /** Paystack subunits: a non-negative integer (ExactJson keeps it as text). */
    private static function minor(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^(0|[1-9][0-9]{0,14})$/D', $value) === 1 ? (int) $value : null;
    }
}
