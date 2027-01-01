<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Payments;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\GatewayWebhooks;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\RefundHint;
use PaxofiCloud\Application\Payments\TransferHint;
use PaxofiCloud\Application\Payments\WebhookHint;
use PaxofiCloud\Application\Payments\WebhookRejected;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Integration\Payments\Flutterwave\FlutterwaveWebhook;
use PaxofiCloud\Integration\Payments\Paystack\PaystackSignature;
use PaxofiCloud\Integration\Payments\Paystack\PaystackWebhook;
use PaxofiCloud\Integration\Provider\ProviderCredentialSource;

/**
 * Checks and reads webhooks with the webhook secrets alone (WK-1, WK-2).
 * Paystack signs the time and the body (RK-5); its older header is never
 * accepted (RK-6). Flutterwave sends the secret hash itself in `verif-hash`,
 * so its webhooks carry no body signature.
 */
final readonly class SignedGatewayWebhooks implements GatewayWebhooks
{
    /** @param 'dev'|'staging'|'prod' $environment */
    public function __construct(
        private ProviderCredentialSource $secrets,
        private string $environment,
        private Clock $clock,
    ) {
    }

    public function hint(Gateway $gateway, string $rawBody, #[\SensitiveParameter] array $headers): WebhookHint|RefundHint|TransferHint|null
    {
        if (strlen($rawBody) > GatewayResponses::MAX_BODY_BYTES) {
            throw new WebhookRejected('too_large');
        }
        $signature = $headers[match ($gateway) {
            Gateway::Paystack => 'paystack-signature',
            Gateway::Flutterwave => 'verif-hash',
        }] ?? '';
        if ($signature === '') {
            throw new WebhookRejected('signature_missing');
        }
        $secret = $this->secret($gateway);
        if ($gateway === Gateway::Paystack) {
            PaystackSignature::check($rawBody, $signature, $secret, $this->clock->now()->getTimestamp());
        } elseif (!hash_equals($secret, $signature)) {
            throw new WebhookRejected('signature_invalid');
        }
        try {
            $document = GatewayResponses::document($rawBody);
        } catch (GatewayUnavailable) {
            throw new WebhookRejected('malformed');
        }

        return $gateway === Gateway::Paystack ? PaystackWebhook::hint($document) : FlutterwaveWebhook::hint($document);
    }

    private function secret(Gateway $gateway): string
    {
        $connection = match ($gateway) {
            Gateway::Paystack => ProviderConnection::Paystack,
            Gateway::Flutterwave => ProviderConnection::Flutterwave,
        };
        try {
            return $this->secrets->load($connection->credentialId($this->environment))->reveal();
        } catch (\RuntimeException) {
            throw new GatewayUnavailable('credential_missing');
        }
    }
}
