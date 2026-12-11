<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Email\Delivery;

use PaxofiCloud\Application\Contracts\DeliveryReportSource;
use PaxofiCloud\Application\Email\Delivery\DeliveryEvent;
use PaxofiCloud\Application\Email\Delivery\DeliveryOutcome;
use PaxofiCloud\Application\Email\Delivery\DeliveryReason;
use PaxofiCloud\Application\Email\Delivery\DeliveryWebhookRejected;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * Postmark Delivery, Bounce and SpamComplaint webhooks (E-15). Postmark does
 * not sign webhooks; the webhook carries HTTP Basic credentials and the
 * password is compared in constant time (any user name is accepted). The
 * outbox ID comes back in `Metadata.outbox_id` (set by PostmarkEmailSender).
 */
final readonly class PostmarkDeliveryReports implements DeliveryReportSource
{
    /** Bounce `Type` values we report; other types (auto-replies, subscription changes) are not delivery outcomes. */
    private const array BOUNCES = [
        'HardBounce' => [DeliveryOutcome::HardBounce, null],
        'SoftBounce' => [DeliveryOutcome::SoftBounce, null],
        'Transient' => [DeliveryOutcome::Deferred, null],
        'DnsError' => [DeliveryOutcome::SoftBounce, DeliveryReason::DnsError],
        'BadEmailAddress' => [DeliveryOutcome::HardBounce, DeliveryReason::InvalidAddress],
        'SpamNotification' => [DeliveryOutcome::Blocked, DeliveryReason::SpamFilter],
        'Blocked' => [DeliveryOutcome::Blocked, null],
        'ManuallyDeactivated' => [DeliveryOutcome::Blocked, DeliveryReason::Suppressed],
        'SpamComplaint' => [DeliveryOutcome::Complaint, null],
        'Unknown' => [DeliveryOutcome::Failed, null],
        'SMTPApiError' => [DeliveryOutcome::Failed, null],
        'VirusNotification' => [DeliveryOutcome::Failed, null],
    ];

    public function __construct(private ProviderCredential $password)
    {
    }

    public function provider(): string
    {
        return 'postmark';
    }

    public function authenticate(string $rawBody, array $headers, \DateTimeImmutable $now): void
    {
        $presented = $headers['authorization'] ?? '';
        if (preg_match('/^Basic ([A-Za-z0-9+\/]{4,684}={0,2})$/', $presented, $m) !== 1) {
            throw new DeliveryWebhookRejected($presented === '' ? 'credentials_missing' : 'credentials_invalid');
        }
        $pair = base64_decode($m[1], true);
        $colon = is_string($pair) ? strpos($pair, ':') : false;
        if (!is_string($pair) || $colon === false || !DeliveryPayload::same($this->password->reveal(), substr($pair, $colon + 1))) {
            throw new DeliveryWebhookRejected('credentials_invalid');
        }
    }

    public function events(string $rawBody, array $headers): array
    {
        $data = DeliveryPayload::decode($rawBody);
        $record = DeliveryPayload::string($data, 'RecordType', 32);
        if ($record === 'Delivery') {
            $recipient = DeliveryPayload::recipientHash($data['Recipient'] ?? null);
            $at = DeliveryPayload::isoTime($data['DeliveredAt'] ?? null);
            $mapping = [DeliveryOutcome::Delivered, null];
        } elseif ($record === 'Bounce' || $record === 'SpamComplaint') {
            $type = $record === 'SpamComplaint' ? 'SpamComplaint' : DeliveryPayload::string($data, 'Type', 32);
            if ($type === null || !isset(self::BOUNCES[$type])) {
                return [];
            }
            $recipient = DeliveryPayload::recipientHash($data['Email'] ?? null);
            $at = DeliveryPayload::isoTime($data['BouncedAt'] ?? null);
            $mapping = self::BOUNCES[$type];
        } else {
            return [];
        }
        $messageId = DeliveryPayload::messageId($data['MessageID'] ?? null);
        $metadata = $data['Metadata'] ?? null;
        $outboxId = is_array($metadata) && is_string($metadata['outbox_id'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $metadata['outbox_id']) === 1
            ? $metadata['outbox_id'] : null;
        if ($recipient === null || $at === null || ($messageId === null && $outboxId === null)) {
            return [];
        }
        $id = $data['ID'] ?? '';

        return [new DeliveryEvent(
            'postmark',
            DeliveryPayload::dedupeKey('postmark', (string) ($messageId ?? $outboxId), $record, is_scalar($id) ? (string) $id : '', (string) $at->format('U.u'), $recipient),
            $mapping[0],
            $mapping[1],
            $at,
            $messageId,
            $outboxId,
            [$recipient],
        )];
    }
}
