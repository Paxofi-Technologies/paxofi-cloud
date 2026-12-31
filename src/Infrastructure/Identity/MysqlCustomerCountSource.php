<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Identity;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\CustomerCountSource;
use PaxofiCloud\Application\Identity\CustomerTally;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Identity §6.38: one aggregate query over identities, with the account each
 * one owns. It reads no column it does not count and returns no row of
 * customer data. Staff are in staff_members and never in identities.
 */
final readonly class MysqlCustomerCountSource implements CustomerCountSource
{
    /** Statuses an order reaches only after it was paid (OrderStatus::next()); a cancelled order may never have been paid, so it is left out. */
    public const array PAID_STATUSES = [
        OrderStatus::Paid,
        OrderStatus::FraudReview,
        OrderStatus::Fulfilling,
        OrderStatus::Fulfilled,
        OrderStatus::PartiallyFulfilled,
        OrderStatus::Failed,
    ];

    public function __construct(private Repository $repository)
    {
    }

    public function tally(\DateTimeImmutable $newSince): CustomerTally
    {
        $params = ['since' => $newSince->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')];
        $paid = [];
        foreach (self::PAID_STATUSES as $i => $status) {
            $params['paid' . $i] = $status->value;
            $paid[] = ':paid' . $i;
        }
        $row = $this->repository->fetchAll(
            "SELECT
                COALESCE(SUM(c.is_test = 0 AND c.status IN ('active', 'suspended')), 0) AS customers,
                COALESCE(SUM(c.is_test = 0 AND c.status IN ('active', 'suspended') AND c.created_at >= :since), 0) AS new_this_month,
                COALESCE(SUM(c.is_test = 0 AND c.status IN ('active', 'suspended') AND c.has_paid = 1), 0) AS paid,
                COALESCE(SUM(c.is_test = 0 AND c.status = 'suspended'), 0) AS suspended,
                COALESCE(SUM(c.is_test = 0 AND c.status = 'pending_verification'), 0) AS unconfirmed,
                COALESCE(SUM(c.is_test = 1), 0) AS test_left_out
             FROM (
                SELECT i.status, i.created_at,
                    EXISTS (SELECT 1 FROM account_members m JOIN hosting_test_customers t ON t.account_id = m.account_id
                            WHERE m.identity_id = i.id AND m.role = 'owner') AS is_test,
                    EXISTS (SELECT 1 FROM account_members m JOIN orders o ON o.account_id = m.account_id
                            WHERE m.identity_id = i.id AND m.role = 'owner' AND o.status IN (" . implode(', ', $paid) . ')) AS has_paid
                FROM identities i
             ) c',
            $params,
        )[0] ?? [];

        return new CustomerTally(
            Row::int($row, 'customers'),
            Row::int($row, 'new_this_month'),
            Row::int($row, 'paid'),
            Row::int($row, 'suspended'),
            Row::int($row, 'unconfirmed'),
            Row::int($row, 'test_left_out'),
        );
    }
}
