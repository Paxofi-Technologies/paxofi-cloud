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
 * Brevo transactional webhooks (E-15). Brevo does not sign them, so the
 * webhook is created with `Authorization: Bearer <token>` (its auth setting or
 * a custom header) and we compare that in constant time. One event per
 * request, or a JSON array when batching is on. The outbox ID comes back in
 * `X-Mailin-custom` (set by BrevoEmailSender, E-14).
 */
final readonly class BrevoDeliveryReports implements DeliveryReportSource
{
    /** @var array<string, array{DeliveryOutcome, ?DeliveryReason}> */
    private const array EVENTS = [
        'delivered' => [DeliveryOutcome::Delivered, null],
        'deferred' => [DeliveryOutcome::Deferred, null],
        'soft_bounce' => [DeliveryOutcome::SoftBounce, null],
        'hard_bounce' => [DeliveryOutcome::HardBounce, null],
        'invalid_email' => [DeliveryOutcome::HardBounce, DeliveryReason::InvalidAddress],
        'spam' => [DeliveryOutcome::Complaint, null],
        'blocked' => [DeliveryOutcome::Blocked, null],
        'error' => [DeliveryOutcome::Failed, null],
    ];

    public function __construct(private ProviderCredential $token)
    {
    }

    public function provider(): string
    {
        return 'brevo';
    }

    public function authenticate(string $rawBody, array $headers, \DateTimeImmutable $now): void
    {
        $presented = $headers['authorization'] ?? null;
        if ($presented === null || $presented === '') {
            throw new DeliveryWebhookRejected('credentials_missing');
        }
        if (!DeliveryPayload::same('Bearer ' . $this->token->reveal(), $presented)) {
            throw new DeliveryWebhookRejected('credentials_invalid');
        }
    }

    public function events(string $rawBody, array $headers): array
    {
        $data = DeliveryPayload::decode($rawBody);
        $items = array_is_list($data) ? $data : [$data];
        $events = [];
        foreach ($items as $item) {
            if (is_array($item) && ($event = self::event($item)) !== null) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /** @param array<mixed> $item */
    private static function event(array $item): ?DeliveryEvent
    {
        $kind = DeliveryPayload::string($item, 'event', 32);
        if ($kind === null || !isset(self::EVENTS[$kind])) {
            return null;
        }
        $recipient = DeliveryPayload::recipientHash($item['email'] ?? null);
        $at = DeliveryPayload::unixTime($item['ts_event'] ?? null) ?? DeliveryPayload::unixTime($item['ts'] ?? null);
        $messageId = DeliveryPayload::messageId($item['message-id'] ?? null);
        $custom = DeliveryPayload::string($item, 'X-Mailin-custom', 64);
        $outboxId = $custom !== null && preg_match('/^outbox:([a-f0-9]{32})$/', $custom, $m) === 1 ? $m[1] : null;
        // Mail through Brevo's SMTP relay carries our own Message-ID, <outbox id@our domain> (E-14).
        if ($outboxId === null && $messageId !== null && preg_match('/^<([a-f0-9]{32})@[a-z0-9.-]+>$/', $messageId, $m) === 1) {
            $outboxId = $m[1];
        }
        if ($recipient === null || $at === null || ($messageId === null && $outboxId === null)) {
            return null;
        }
        [$outcome, $reason] = self::EVENTS[$kind];

        return new DeliveryEvent(
            'brevo',
            DeliveryPayload::dedupeKey('brevo', (string) ($messageId ?? $outboxId), $kind, (string) $at->getTimestamp(), $recipient),
            $outcome,
            $reason,
            $at,
            $messageId,
            $outboxId,
            [$recipient],
        );
    }
}
