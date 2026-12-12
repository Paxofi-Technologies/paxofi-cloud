<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Email;

use PaxofiCloud\Application\Contracts\TransactionalEmailSender;
use PaxofiCloud\Application\Email\DeliveryAlerts;
use PaxofiCloud\Application\Email\DeliveryFailureKind;
use PaxofiCloud\Application\Email\EmailDeliveryFailed;
use PaxofiCloud\Application\Email\EmailMessage;
use PaxofiCloud\Application\Email\EmailReceipt;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * Brevo transactional API (CEO decision 2026-12-11, threat model E-14).
 * POST /v3/smtp/email with the key in Brevo's `api-key` header. The outbox ID
 * travels as Brevo's idempotency key (E-5) and as X-Mailin-custom, which Brevo
 * echoes in its delivery events so they can be matched to the outbox row.
 */
final readonly class BrevoEmailSender implements TransactionalEmailSender
{
    public const string BASE_URL = 'https://api.brevo.com/v3';

    public function __construct(
        private ProviderTransport $transport,
        private ProviderCredential $apiKey,
        private Sender $from,
    ) {
    }

    public static function endpoint(): ProviderEndpoint
    {
        return new ProviderEndpoint(self::BASE_URL, 'api-key', '');
    }

    public function name(): string
    {
        return 'brevo';
    }

    public function send(EmailMessage $message): EmailReceipt
    {
        $request = ProviderRequest::post('/smtp/email', [
            'sender' => ['name' => $this->from->name, 'email' => $this->from->address->value],
            'to' => [['email' => $message->to->value]],
            'subject' => $message->subject,
            'textContent' => $message->textBody,
            'htmlContent' => $message->htmlBody,
            'tags' => [$message->tag],
            'headers' => [
                'idempotencyKey' => $message->idempotencyKey,
                'X-Mailin-custom' => 'outbox:' . $message->idempotencyKey,
            ],
        ]);

        try {
            $response = $this->transport->send(self::BASE_URL, $request, $this->apiKey);
        } catch (TransportFailure $e) {
            throw new EmailDeliveryFailed(DeliveryFailureKind::Transient, $this->name(), 'Brevo unreachable: ' . $e->getMessage(), $e);
        }

        if ($response->isSuccess()) {
            try {
                $id = $response->json()['messageId'] ?? null;
            } catch (MalformedProviderResponse) {
                $id = null;
            }
            if (is_string($id) && preg_match('/^[\x21-\x7e]{1,128}$/', $id) === 1) {
                return new EmailReceipt($this->name(), $id);
            }

            throw new EmailDeliveryFailed(DeliveryFailureKind::Transient, $this->name(), 'Brevo returned success without a usable message ID.');
        }

        // 402 = the account is out of credits (e.g. the free daily quota):
        // fail over and retry later rather than dead-lettering (E-14, M-17), and
        // tell staff (E-17 c).
        $kind = $response->status === 402 ? DeliveryFailureKind::Transient : HttpStatusClassifier::kind($response->status);

        throw new EmailDeliveryFailed(
            $kind,
            $this->name(),
            $response->status === 402
                ? 'Brevo refused the message: the account is out of email credits (HTTP 402).'
                : sprintf('Brevo refused the message (HTTP %d).', $response->status),
            alertCode: $response->status === 402 ? DeliveryAlerts::QUOTA_EXHAUSTED : null,
        );
    }
}
