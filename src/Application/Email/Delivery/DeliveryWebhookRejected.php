<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email\Delivery;

/** A delivery webhook we refuse, with a fixed reason code (E-15). */
final class DeliveryWebhookRejected extends \RuntimeException
{
    public const array REASONS = ['credentials_missing', 'credentials_invalid', 'timestamp_out_of_window', 'malformed'];

    public function __construct(public readonly string $reason)
    {
        if (!in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('Unknown delivery webhook rejection reason.');
        }
        parent::__construct('Delivery webhook rejected: ' . $reason);
    }

    public function isAuthentication(): bool
    {
        return $this->reason !== 'malformed';
    }
}
