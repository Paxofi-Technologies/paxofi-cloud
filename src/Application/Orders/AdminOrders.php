<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Orders;

use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\AdminOrderSearch;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The admin Orders screen (payments threat model PY-21, PT-32 to PT-37):
 * read-only, for staff with `customer.view`. Searches and order views are
 * audited, at most once per staff member per search per minute and per order
 * per five minutes, and never with the search term itself.
 */
final readonly class AdminOrders
{
    public const int REQUESTS_PER_MINUTE = 120;
    public const int SEARCH_RECORD_WINDOW_SECONDS = 60;
    public const int VIEW_RECORD_WINDOW_SECONDS = 300;

    public function __construct(
        private StaffAuthorizer $authorizer,
        private AdminOrderSearch $search,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        /** THREAT-MODEL-PROVISIONING.md PV-123: the order's registered domains and their privacy. */
        private ?DomainPrivacyStore $domains = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input query-string values
     * @return array{statuses: list<string>, next_before: ?string, orders: list<array<string, mixed>>}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     * @throws AdminOrdersThrottled
     * @throws \InvalidArgumentException naming a filter that is not accepted
     */
    public function page(string $staffId, array $input, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::CustomerView, $client);
        $this->throttle($staffId);
        $query = AdminOrderQuery::from($input);

        // One more than a page tells us whether an older page exists.
        $rows = $this->search->search($query, AdminOrderQuery::PAGE_SIZE + 1);
        $more = count($rows) > AdminOrderQuery::PAGE_SIZE;
        $rows = array_slice($rows, 0, AdminOrderQuery::PAGE_SIZE);

        $filters = $query->filters();
        // A different term is a different search, so the term's (already hashed or exact) value keys the de-duplication; only its kind is recorded (PT-35).
        $key = 'orders-searched:' . $staffId . ':' . hash('sha256', json_encode([$filters, $query->searchValue], JSON_THROW_ON_ERROR));
        if ($this->limiter->hit($key, 1, self::SEARCH_RECORD_WINDOW_SECONDS) === 0) {
            $details = ['subject' => $staffId, 'rows' => count($rows)];
            foreach ($filters as $name => $value) {
                $details['filter_' . $name] = $value;
            }
            $this->audit->record(AuditEventType::ORDER_SEARCHED, AuditEvent::SUCCESS, $client, details: $details);
        }

        $last = $rows === [] ? null : $rows[array_key_last($rows)];

        return [
            'statuses' => array_map(static fn (OrderStatus $s): string => $s->value, OrderStatus::cases()),
            'next_before' => $more && $last !== null ? $last['cursor'] : null,
            'orders' => array_map(static function (array $row): array {
                unset($row['cursor']);

                return $row;
            }, $rows),
        ];
    }

    /**
     * @return ?array<string, mixed> null when there is no such order
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     * @throws AdminOrdersThrottled
     * @throws \InvalidArgumentException when the id is not an order id
     */
    public function detail(string $staffId, string $orderId, ClientContext $client): ?array
    {
        $this->authorizer->authorize($staffId, Permission::CustomerView, $client);
        $this->throttle($staffId);
        $orderId = strtolower($orderId);
        if (preg_match('/^[0-9a-f]{32}$/', $orderId) !== 1) {
            throw new \InvalidArgumentException('id');
        }

        $detail = $this->search->detail($orderId);
        if ($detail === null) {
            return null;
        }

        $customer = $detail['customer'] ?? null;
        $account = is_array($customer) && is_string($customer['account_id'] ?? null) ? $customer['account_id'] : null;
        if ($this->limiter->hit('order-viewed:' . $staffId . ':' . $orderId, 1, self::VIEW_RECORD_WINDOW_SECONDS) === 0) {
            $this->audit->record(AuditEventType::ORDER_VIEWED, AuditEvent::SUCCESS, $client, accountId: $account, details: ['subject' => $staffId, 'order' => $orderId]);
        }

        if ($this->domains !== null) {
            $detail['domains'] = array_map(static fn (OwnedDomain $d): array => $d->toStaffArray(), $this->domains->forOrder($orderId));
        }

        return $detail;
    }

    private function throttle(string $staffId): void
    {
        $wait = $this->limiter->hit('admin-orders:' . $staffId, self::REQUESTS_PER_MINUTE, 60);
        if ($wait > 0) {
            throw new AdminOrdersThrottled($wait);
        }
    }
}
