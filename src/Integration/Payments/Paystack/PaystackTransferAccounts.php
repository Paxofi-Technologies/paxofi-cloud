<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Payments\Paystack;

use PaxofiCloud\Application\Contracts\BankTransferGateway;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\Transfers\IssuedTransferAccount;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountRequest;
use PaxofiCloud\Application\Payments\Transfers\TransferReference;
use PaxofiCloud\Application\Payments\Transfers\TransferVerification;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\GatewayMode;
use PaxofiCloud\Integration\Payments\GatewayCredential;
use PaxofiCloud\Integration\Payments\GatewayResponses;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredentialSource;

/**
 * Paystack dedicated virtual accounts (THREAT-MODEL-PAYMENTS.md §21), over
 * the same allow-listed transport and key as PaystackClient.
 *
 * Opening: `POST /customer` (Paystack answers with the existing customer when
 * the email is known), then `POST /dedicated_account` for that customer. With
 * a test key the account comes from Paystack's test bank. Nothing but the
 * four BT-2 fields is sent, and no BVN (BT-3).
 *
 * Verifying (BT-5): `GET /transaction/verify/:reference` with Paystack's own
 * reference. Only the status, mode, amount, currency, transaction ID, fee,
 * time, channel, customer code and receiving account number are read. The
 * sender's name, bank and account number in the same answer are never read.
 */
final readonly class PaystackTransferAccounts implements BankTransferGateway
{
    /** Paystack's bank for test accounts (Nigeria only). In live mode Paystack picks the bank. */
    public const string TEST_BANK = 'test-bank';

    /** Paystack's fixed answer (403) when a restricted key lacks the permission a call needs (RK-9). */
    private const string NOT_PERMITTED = 'restricted key is not permitted';

    public function __construct(
        private ProviderTransport $transport,
        private ProviderCredentialSource $credentials,
        private string $credentialId,
        private GatewayMode $mode,
    ) {
    }

    public function openAccount(TransferAccountRequest $request): IssuedTransferAccount
    {
        $customer = $this->data($this->send(ProviderRequest::post('/customer', [
            'email' => $request->email,
            'first_name' => $request->firstName,
            'last_name' => $request->lastName,
            'phone' => $request->phone,
        ])));
        $code = $customer['customer_code'] ?? null;
        if (!is_string($code) || preg_match(IssuedTransferAccount::CUSTOMER_CODE, $code) !== 1) {
            throw new GatewayUnavailable('malformed');
        }

        $body = ['customer' => $code, 'first_name' => $request->firstName, 'last_name' => $request->lastName, 'phone' => $request->phone];
        if ($this->mode === GatewayMode::Test) {
            $body['preferred_bank'] = self::TEST_BANK;
        }
        $account = $this->data($this->send(ProviderRequest::post('/dedicated_account', $body)));
        $owner = $account['customer'] ?? null;
        $bank = $account['bank'] ?? null;
        if (!is_array($owner) || ($owner['customer_code'] ?? null) !== $code || !is_array($bank)
            || ($account['active'] ?? null) !== true || ($account['currency'] ?? 'NGN') !== 'NGN') {
            throw new GatewayUnavailable('malformed');
        }
        try {
            return new IssuedTransferAccount(
                $code,
                GatewayResponses::transactionId($account['id'] ?? null) ?? '',
                is_string($account['account_number'] ?? null) ? $account['account_number'] : '',
                IssuedTransferAccount::text($account['account_name'] ?? null, 120) ?? '',
                IssuedTransferAccount::text($bank['name'] ?? null, 80) ?? '',
            );
        } catch (\InvalidArgumentException) {
            throw new GatewayUnavailable('malformed');
        }
    }

    public function verifyTransfer(string $reference): TransferVerification
    {
        if (TransferReference::valid($reference) === null) {
            throw new \InvalidArgumentException('Not a transfer reference.');
        }
        $response = $this->send(ProviderRequest::get('/transaction/verify/' . rawurlencode($reference)));
        GatewayResponses::failIfUnusable($response->status);
        if ($response->status === 400 || $response->status === 404) {
            return new TransferVerification($reference, PaymentOutcome::NotFound);
        }
        if ($response->status >= 300) {
            throw new GatewayUnavailable('provider_error');
        }
        $document = GatewayResponses::document($response->body);
        $data = $document['data'] ?? null;
        if (($document['status'] ?? null) !== true || !is_array($data) || ($data['reference'] ?? null) !== $reference) {
            throw new GatewayUnavailable('malformed');
        }
        // PY-4, PT-105: a test payment is never money in production.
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
        if ($outcome === PaymentOutcome::Succeeded && ($currency === null || $amount === null || $amount <= 0 || $id === null)) {
            throw new GatewayUnavailable('malformed');
        }
        $fee = self::minor($data['fees'] ?? null);
        $authorization = is_array($data['authorization'] ?? null) ? $data['authorization'] : [];
        $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $channel = $data['channel'] ?? $authorization['channel'] ?? null;
        $code = $customer['customer_code'] ?? null;
        $receiving = $authorization['receiver_bank_account_number'] ?? null;

        return new TransferVerification(
            $reference,
            $outcome,
            $currency !== null && $amount !== null ? new Money($amount, $currency) : null,
            $id,
            is_string($channel) && preg_match('/^[a-z_]{1,32}$/D', $channel) === 1 ? $channel : null,
            is_string($code) && preg_match(IssuedTransferAccount::CUSTOMER_CODE, $code) === 1 ? $code : null,
            is_string($receiving) && preg_match(IssuedTransferAccount::ACCOUNT_NUMBER, $receiving) === 1 ? $receiving : null,
            $currency !== null && $fee !== null ? new Money($fee, $currency) : null,
            GatewayResponses::timestamp($data['paid_at'] ?? null),
        );
    }

    /**
     * The `data` object of a successful create call. A 4xx other than
     * 401/403/429 is Paystack refusing the request (for example the feature
     * is not enabled for the business), which retrying will not change.
     *
     * @return array<array-key, mixed>
     */
    private function data(ProviderResponse $response): array
    {
        GatewayResponses::failIfUnusable($response->status);
        if ($response->status >= 400) {
            throw new GatewayUnavailable('rejected');
        }
        $document = GatewayResponses::document($response->body);
        $data = $document['data'] ?? null;
        if ($response->status >= 300 || ($document['status'] ?? null) !== true || !is_array($data)) {
            throw new GatewayUnavailable('malformed');
        }

        return $data;
    }

    private function send(ProviderRequest $request): ProviderResponse
    {
        $credential = $this->credential();
        try {
            $response = $this->transport->send(PaystackClient::BASE_URL, $request, $credential->bearer());
        } catch (TransportFailure) {
            throw new GatewayUnavailable('transport');
        }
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
