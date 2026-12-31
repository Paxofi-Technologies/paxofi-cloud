<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity;

use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\CustomerCountSource;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The customer count on the staff Overview (identity §6.38, T-85). Needs
 * `reports.view`, checked here again after the admin gate. Returns counts
 * and times only. "This month" is the calendar month in Lagos, as the rest
 * of the staff console shows dates.
 */
final readonly class CustomerCounts
{
    public const string TIMEZONE = 'Africa/Lagos';

    public function __construct(
        private StaffAuthorizer $authorizer,
        private CustomerCountSource $source,
        private Clock $clock,
    ) {
    }

    /**
     * @return array{customers: int, new_this_month: int, paid: int, suspended: int, unconfirmed: int, test_left_out: int, month_start: string, counted_at: string}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::ReportsView, $client);
        $now = $this->clock->now();
        $monthStart = self::monthStart($now);
        $tally = $this->source->tally($monthStart);

        return [
            'customers' => $tally->customers,
            'new_this_month' => $tally->newThisMonth,
            'paid' => $tally->paid,
            'suspended' => $tally->suspended,
            'unconfirmed' => $tally->unconfirmed,
            'test_left_out' => $tally->testLeftOut,
            'month_start' => $monthStart->format(\DateTimeInterface::ATOM),
            'counted_at' => $now->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
        ];
    }

    /** Midnight on the 1st of the current month in Lagos, as a UTC moment. */
    public static function monthStart(\DateTimeImmutable $now): \DateTimeImmutable
    {
        $local = $now->setTimezone(new \DateTimeZone(self::TIMEZONE));

        return $local->setDate((int) $local->format('Y'), (int) $local->format('n'), 1)->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'));
    }
}
