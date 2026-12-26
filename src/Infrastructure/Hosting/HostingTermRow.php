<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use PaxofiCloud\Application\Hosting\HostingService;
use PaxofiCloud\Application\Hosting\HostingTerm;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Reads the current term of a hosting service `s` (THREAT-MODEL-HOSTING.md HO-40, HO-48). */
final class HostingTermRow
{
    /** Whether the current term is a renewal: its price is then a renewal price. */
    public const string RENEWED = "EXISTS (SELECT 1 FROM hosting_renewals rt WHERE rt.service_id = s.id AND rt.state = 'paid' AND rt.term_start = s.term_started_at)";
    public const string LIVE = "s.state IN ('active', 'suspended')";
    /** HO-72: days staff gave for the present paid period of service `s`. */
    public const string EXTRA = 'COALESCE((SELECT xd.days FROM hosting_extra_days xd WHERE xd.service_id = s.id AND xd.term_end = s.paid_until), 0)';
    public const string COLUMNS = 's.id, s.account_id, s.order_id, s.line_no, s.domain, s.plan_id, s.package, s.cycle, s.server_id, s.user_name, s.state, s.simulated,
        s.plan_name, s.term_started_at, s.paid_until, s.term_price_minor, s.currency, ' . self::RENEWED . ' AS renewed';

    /** @param array<string, mixed> $row */
    public static function map(array $row): HostingTerm
    {
        return new HostingTerm(
            new HostingService(
                Row::string($row, 'id'),
                Row::string($row, 'account_id'),
                Row::string($row, 'order_id'),
                Row::int($row, 'line_no'),
                Row::string($row, 'domain'),
                Row::string($row, 'plan_id'),
                Row::string($row, 'package'),
                BillingCycle::from(Row::string($row, 'cycle')),
                Row::string($row, 'server_id'),
                Row::string($row, 'user_name'),
                ServiceState::from(Row::string($row, 'state')),
                Row::int($row, 'simulated') === 1,
            ),
            Row::string($row, 'plan_name'),
            self::time($row, 'term_started_at'),
            self::time($row, 'paid_until'),
            Row::int($row, 'term_price_minor'),
            Currency::from(Row::string($row, 'currency')),
            Row::int($row, 'renewed') === 1,
        );
    }

    /** @param array<string, mixed> $row */
    public static function time(array $row, string $key): \DateTimeImmutable
    {
        return new \DateTimeImmutable(Row::string($row, $key), new \DateTimeZone('UTC'));
    }
}
