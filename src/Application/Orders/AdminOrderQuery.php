<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Orders;

use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Domain\Orders\OrderStatus;

/**
 * A staff search of orders (payments threat model PY-21, PT-33, PT-35,
 * PT-36): newest first, a page at a time, narrowed by status, "needs
 * attention" and one exact-match search term. Every value is checked against
 * a fixed list or pattern here, before it reaches a query, and is then bound.
 * An email address is reduced to its lookup hash at once: the address itself
 * goes no further.
 */
final readonly class AdminOrderQuery
{
    public const int PAGE_SIZE = 50;

    public const string SEARCH_ORDER_NUMBER = 'order_number';
    public const string SEARCH_INVOICE_NUMBER = 'invoice_number';
    public const string SEARCH_PAYMENT_REFERENCE = 'payment_reference';
    public const string SEARCH_ID = 'id';
    public const string SEARCH_EMAIL = 'email';

    private const string CURSOR = '/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2}\.\d{6})_([0-9a-f]{32})$/';

    private function __construct(
        public ?OrderStatus $status,
        public bool $attention,
        public ?string $searchKind,
        public ?string $searchValue,
        public ?string $beforePlacedAt,
        public ?string $beforeId,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input query-string values
     * @throws \InvalidArgumentException naming the field that is not accepted
     */
    public static function from(array $input): self
    {
        foreach (array_keys($input) as $name) {
            if (!in_array($name, ['status', 'attention', 'q', 'before'], true)) {
                throw new \InvalidArgumentException('unknown');
            }
        }
        $value = static function (string $name) use ($input): ?string {
            $raw = $input[$name] ?? null;
            if ($raw === null || $raw === '') {
                return null;
            }
            if (!is_string($raw) || strlen($raw) > 254) {
                throw new \InvalidArgumentException($name);
            }

            return $raw;
        };

        $status = $value('status');
        $orderStatus = $status === null ? null : OrderStatus::tryFrom($status);
        if ($status !== null && $orderStatus === null) {
            throw new \InvalidArgumentException('status');
        }

        $attention = $value('attention');
        if ($attention !== null && $attention !== '1') {
            throw new \InvalidArgumentException('attention');
        }

        [$kind, $term] = self::search($value('q'));

        $before = $value('before');
        $beforePlacedAt = null;
        $beforeId = null;
        if ($before !== null) {
            $time = preg_match(self::CURSOR, $before, $m) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $m[1] . ' ' . $m[2], new \DateTimeZone('UTC')) : false;
            // A real moment only: an overflowing date such as month 13 would otherwise roll over.
            if ($time === false || $time->format('Y-m-d H:i:s.u') !== $m[1] . ' ' . $m[2]) {
                throw new \InvalidArgumentException('before');
            }
            $beforePlacedAt = $m[1] . ' ' . $m[2];
            $beforeId = $m[3];
        }

        return new self($orderStatus, $attention === '1', $kind, $term, $beforePlacedAt, $beforeId);
    }

    /** The cursor for the page after a row placed at `$placedAt` (`Y-m-d H:i:s.u`, UTC). */
    public static function cursor(string $placedAt, string $id): string
    {
        return str_replace(' ', 'T', $placedAt) . '_' . $id;
    }

    /**
     * The filters as fixed codes for the `order.searched` event (PT-35): the
     * kind of search term, never the term. The page position is left out.
     *
     * @return array<string, string>
     */
    public function filters(): array
    {
        return array_filter([
            'status' => $this->status?->value,
            'attention' => $this->attention ? 'yes' : null,
            'search' => $this->searchKind,
        ], static fn (?string $v): bool => $v !== null);
    }

    /**
     * One exact-match term: its kind and the value to bind (PT-33).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function search(?string $q): array
    {
        if ($q === null) {
            return [null, null];
        }
        $q = trim($q);
        $upper = strtoupper($q);
        if (preg_match('/^PXO-\d{4}-\d{6,12}$/', $upper) === 1) {
            return [self::SEARCH_ORDER_NUMBER, $upper];
        }
        if (preg_match('/^PXC-\d{4}-\d{6,12}$/', $upper) === 1) {
            return [self::SEARCH_INVOICE_NUMBER, $upper];
        }
        if (preg_match('/^PXC-[0-7][0-9A-HJKMNP-TV-Z]{25}$/', $upper) === 1) {
            return [self::SEARCH_PAYMENT_REFERENCE, $upper];
        }
        if (preg_match('/^[0-9a-f]{32}$/', strtolower($q)) === 1) {
            return [self::SEARCH_ID, strtolower($q)];
        }
        if (str_contains($q, '@')) {
            // The lookup hash is what identities are indexed by; the address is not kept (PT-35).
            try {
                return [self::SEARCH_EMAIL, (new EmailAddress($q))->hash()];
            } catch (\InvalidArgumentException) {
                throw new \InvalidArgumentException('q');
            }
        }

        throw new \InvalidArgumentException('q');
    }
}
