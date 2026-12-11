<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email\Delivery;

use PaxofiCloud\Application\Email\EmailAddress;

/**
 * Filters for the staff delivery view (E-15). An address filter is turned
 * into its hash here and the address itself is dropped (M-23).
 */
final readonly class EmailDeliveryFilter
{
    public const array STATUSES = ['pending', 'sending', 'sent', 'dead'];

    private function __construct(
        public ?string $recipientHash,
        public ?string $status,
        public ?string $outcome,
        public ?string $before,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input query-string values
     * @throws \InvalidArgumentException naming the field that is not accepted
     */
    public static function from(array $input): self
    {
        foreach (array_keys($input) as $key) {
            if (!in_array($key, ['email', 'status', 'outcome', 'before'], true)) {
                throw new \InvalidArgumentException('filter');
            }
        }
        $email = self::text($input, 'email');
        $hash = null;
        if ($email !== null) {
            try {
                $hash = (new EmailAddress($email))->hash();
            } catch (\InvalidArgumentException) {
                throw new \InvalidArgumentException('email');
            }
        }
        $status = self::text($input, 'status');
        if ($status !== null && !in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('status');
        }
        $outcome = self::text($input, 'outcome');
        if ($outcome !== null && $outcome !== 'none' && DeliveryOutcome::tryFrom($outcome) === null) {
            throw new \InvalidArgumentException('outcome');
        }
        $before = self::text($input, 'before');
        if ($before !== null && preg_match('/^[a-f0-9]{32}$/', $before) !== 1) {
            throw new \InvalidArgumentException('before');
        }

        return new self($hash, $status, $outcome, $before);
    }

    /** @param array<array-key, mixed> $input */
    private static function text(array $input, string $key): ?string
    {
        $value = $input[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || strlen($value) > 254) {
            throw new \InvalidArgumentException($key);
        }

        return trim($value);
    }
}
