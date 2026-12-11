<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email\Delivery;

/**
 * One delivery report, reduced to what may be stored (E-15). The recipient
 * address is only ever held as its SHA-256 (the same hash as the outbox row),
 * so it can be compared but never kept.
 *
 * @phpstan-type Provider 'brevo'|'postmark'|'resend'
 */
final readonly class DeliveryEvent
{
    /**
     * @param string $provider 'brevo', 'postmark' or 'resend'
     * @param list<string> $recipientHashes SHA-256 of each lower-cased recipient the event names
     */
    public function __construct(
        public string $provider,
        public string $dedupeKey,
        public DeliveryOutcome $outcome,
        public ?DeliveryReason $reason,
        public \DateTimeImmutable $occurredAt,
        public ?string $providerMessageId,
        public ?string $outboxId,
        public array $recipientHashes,
    ) {
        if (!in_array($provider, DeliveryReports::PROVIDERS, true)) {
            throw new \InvalidArgumentException('Unknown delivery report provider.');
        }
        if (preg_match('/^[a-f0-9]{64}$/', $dedupeKey) !== 1) {
            throw new \InvalidArgumentException('Dedupe key must be a SHA-256 hex digest.');
        }
        if ($providerMessageId !== null && preg_match('/^[\x21-\x7e]{1,128}$/', $providerMessageId) !== 1) {
            throw new \InvalidArgumentException('Provider message ID must be 1-128 printable characters.');
        }
        if ($outboxId !== null && preg_match('/^[a-f0-9]{32}$/', $outboxId) !== 1) {
            throw new \InvalidArgumentException('Outbox ID must be 32 hex characters.');
        }
        if ($recipientHashes === []) {
            throw new \InvalidArgumentException('A delivery event must name its recipient.');
        }
        foreach ($recipientHashes as $hash) {
            if (preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
                throw new \InvalidArgumentException('Recipient hashes must be SHA-256 hex digests.');
            }
        }
    }

    public static function hashRecipient(string $address): string
    {
        return hash('sha256', strtolower(trim($address)));
    }
}
