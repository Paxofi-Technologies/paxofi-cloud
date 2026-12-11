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
 * Resend webhooks, signed with Svix (E-15): HMAC-SHA256 over
 * "svix-id.svix-timestamp.body" with the base64 key after `whsec_`, sent as
 * one or more space-separated `v1,<base64>` values. The timestamp must be
 * within five minutes, and the Svix message ID is the dedupe key, so a
 * replay is refused or stored once (M-20).
 */
final readonly class ResendDeliveryReports implements DeliveryReportSource
{
    public const int TOLERANCE_SECONDS = 300;

    private const array EVENTS = [
        'email.delivered' => [DeliveryOutcome::Delivered, null],
        'email.delivery_delayed' => [DeliveryOutcome::Deferred, null],
        'email.complained' => [DeliveryOutcome::Complaint, null],
        'email.failed' => [DeliveryOutcome::Failed, null],
        'email.suppressed' => [DeliveryOutcome::Blocked, DeliveryReason::Suppressed],
    ];

    public function __construct(private ProviderCredential $secret)
    {
        if (preg_match('/^whsec_[A-Za-z0-9+\/]{16,256}={0,2}$/', $secret->reveal()) !== 1) {
            throw new \InvalidArgumentException('EMAIL_WEBHOOK_RESEND_SECRET must be the whsec_ signing secret.');
        }
    }

    public function provider(): string
    {
        return 'resend';
    }

    public function authenticate(string $rawBody, array $headers, \DateTimeImmutable $now): void
    {
        $id = $headers['svix-id'] ?? '';
        $timestamp = $headers['svix-timestamp'] ?? '';
        $signatures = $headers['svix-signature'] ?? '';
        if ($id === '' || $timestamp === '' || $signatures === '') {
            throw new DeliveryWebhookRejected('credentials_missing');
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1 || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            throw new DeliveryWebhookRejected('credentials_invalid');
        }
        if (abs($now->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            throw new DeliveryWebhookRejected('timestamp_out_of_window');
        }
        $key = base64_decode(substr($this->secret->reveal(), strlen('whsec_')), true);
        if ($key === false) {
            throw new DeliveryWebhookRejected('credentials_invalid');
        }
        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $rawBody, $key, true));
        foreach (explode(' ', $signatures, 8) as $candidate) {
            if (str_starts_with($candidate, 'v1,') && hash_equals($expected, substr($candidate, 3))) {
                return;
            }
        }

        throw new DeliveryWebhookRejected('credentials_invalid');
    }

    public function events(string $rawBody, array $headers): array
    {
        $data = DeliveryPayload::decode($rawBody);
        $type = DeliveryPayload::string($data, 'type', 64);
        $payload = $data['data'] ?? null;
        if ($type === null || !is_array($payload)) {
            return [];
        }
        if ($type === 'email.bounced') {
            $bounce = is_array($payload['bounce'] ?? null) ? $payload['bounce'] : [];
            $mapping = [
                ($bounce['type'] ?? null) === 'Transient' ? DeliveryOutcome::SoftBounce : DeliveryOutcome::HardBounce,
                ($bounce['subType'] ?? null) === 'Suppressed' ? DeliveryReason::Suppressed : null,
            ];
        } elseif (isset(self::EVENTS[$type])) {
            $mapping = self::EVENTS[$type];
        } else {
            return [];
        }
        $messageId = DeliveryPayload::messageId($payload['email_id'] ?? null);
        $at = DeliveryPayload::isoTime($data['created_at'] ?? null);
        $recipients = [];
        foreach (is_array($payload['to'] ?? null) ? array_slice($payload['to'], 0, 50) : [] as $to) {
            if (($hash = DeliveryPayload::recipientHash($to)) !== null) {
                $recipients[] = $hash;
            }
        }
        if ($messageId === null || $at === null || $recipients === []) {
            return [];
        }

        return [new DeliveryEvent(
            'resend',
            DeliveryPayload::dedupeKey('resend', $headers['svix-id'] ?? '', $type),
            $mapping[0],
            $mapping[1],
            $at,
            $messageId,
            null,
            $recipients,
        )];
    }
}
