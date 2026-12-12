<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email;

/**
 * Messages are fixed descriptions plus provider status/codes; never addresses
 * or bodies. `alertCode` is an optional fixed code for a failure staff are alerted
 * about, such as `quota_exhausted` (email threat model E-17).
 */
final class EmailDeliveryFailed extends \RuntimeException
{
    public function __construct(
        public readonly DeliveryFailureKind $kind,
        public readonly string $provider,
        string $message,
        ?\Throwable $previous = null,
        public readonly ?string $alertCode = null,
    ) {
        if ($alertCode !== null && preg_match('/^[a-z_]{1,32}$/', $alertCode) !== 1) {
            throw new \InvalidArgumentException('A failure code must be a fixed code.');
        }
        parent::__construct($message, 0, $previous);
    }
}
