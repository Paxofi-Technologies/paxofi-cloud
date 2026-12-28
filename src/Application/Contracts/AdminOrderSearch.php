<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Orders\AdminOrderQuery;

/**
 * Read-only staff view of orders (payments threat model PY-21). Each result
 * is built field by field from an explicit list (PT-34): provider costs, FX
 * sets, checkout URLs, idempotency keys, request hashes and the full bill-to
 * address are never selected.
 */
interface AdminOrderSearch
{
    /**
     * @return list<array{
     *     id: string, number: string, status: string, currency: string, total_minor: int,
     *     placed_at: string, flagged_for_review: bool, account_id: string,
     *     invoice_number: ?string, invoice_status: ?string, attempts: int, last_attempt_state: ?string, outside_refund: bool, needs_staff: bool, refund_failed: bool, refund_undecided: bool,
     *     owner_name: ?string, owner_email: ?string, cursor: string
     * }> newest first, at most $limit
     */
    public function search(AdminOrderQuery $query, int $limit): array;

    /** @return ?array<string, mixed> the order with its lines, invoice, attempts and customer; null when there is none */
    public function detail(string $orderId): ?array;
}
