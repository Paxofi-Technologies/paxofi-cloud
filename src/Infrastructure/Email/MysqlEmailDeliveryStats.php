<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Email;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\EmailDeliveryStats;
use PaxofiCloud\Application\Email\DeliveryAlerts;
use PaxofiCloud\Application\Email\DeliveryCounts;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * MySQL counts for the delivery alerts (email threat model E-17): messages
 * sent per report source, and distinct messages with a hard-bounce or
 * complaint report, since a time. Two fixed, read-only statements; only
 * counts leave this class. Brevo's API and relay count as one source.
 */
final readonly class MysqlEmailDeliveryStats implements EmailDeliveryStats
{
    private const string TIME = 'Y-m-d H:i:s.u';

    private const string SENT = "SELECT provider, COUNT(*) AS n FROM email_outbox
         WHERE status = 'sent' AND sent_at >= :since AND provider IN ('brevo', 'brevo-smtp', 'postmark', 'resend')
         GROUP BY provider";

    private const string REPORTED = "SELECT provider, outcome, COUNT(DISTINCT outbox_id) AS n FROM email_delivery_events
         WHERE occurred_at >= :since AND outcome IN ('hard_bounce', 'complaint')
         GROUP BY provider, outcome";

    public function __construct(private Repository $repository)
    {
    }

    public function since(\DateTimeImmutable $since): array
    {
        $at = ['since' => $since->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME)];
        /** @var array<string, array{sent: int, hard_bounce: int, complaint: int}> $totals */
        $totals = [];
        foreach ($this->repository->fetchAll(self::SENT, $at) as $row) {
            $source = DeliveryAlerts::source(Row::string($row, 'provider'));
            if ($source !== null) {
                $totals[$source] ??= ['sent' => 0, 'hard_bounce' => 0, 'complaint' => 0];
                $totals[$source]['sent'] += Row::int($row, 'n');
            }
        }
        foreach ($this->repository->fetchAll(self::REPORTED, $at) as $row) {
            $source = DeliveryAlerts::source(Row::string($row, 'provider'));
            $outcome = Row::string($row, 'outcome');
            if ($source !== null && ($outcome === 'hard_bounce' || $outcome === 'complaint')) {
                $totals[$source] ??= ['sent' => 0, 'hard_bounce' => 0, 'complaint' => 0];
                $totals[$source][$outcome] += Row::int($row, 'n');
            }
        }

        return array_map(static fn (array $t): DeliveryCounts => new DeliveryCounts($t['sent'], $t['hard_bounce'], $t['complaint']), $totals);
    }
}
