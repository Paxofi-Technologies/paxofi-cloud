<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Provisioning;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalLine;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalStore;
use PaxofiCloud\Application\Provisioning\Renewal\RenewedDomain;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Renewal lines and confirmed renewals in MySQL (THREAT-MODEL-PROVISIONING.md
 * PV-144 to PV-146). `domain_renewals` is insert-only for the runtime user.
 */
final readonly class MysqlRenewalStore implements RenewalStore
{
    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function line(string $orderId, int $lineNo): ?RenewalLine
    {
        $row = $this->repository->fetchAll(
            "SELECT l.order_id, l.line_no, l.domain AS line_domain, l.registrar AS line_registrar, l.years, l.price_minor,
                    o.account_id, o.currency,
                    d.id AS domain_id, d.account_id AS domain_account_id, d.name AS domain_name, d.registrar AS domain_registrar, d.simulated,
                    COALESCE((SELECT MAX(r.expires_at) FROM domain_renewals r
                              WHERE r.domain_id = d.id AND NOT (r.order_id = l.order_id AND r.line_no = l.line_no)), d.expires_at) AS expires_before,
                    (SELECT COUNT(*) FROM domain_renewals r2 WHERE r2.order_id = l.order_id AND r2.line_no = l.line_no) AS recorded
             FROM order_lines l
             JOIN orders o ON o.id = l.order_id
             JOIN domains d ON d.id = l.renews_domain_id
             WHERE l.order_id = :order AND l.line_no = :line AND l.kind = 'domain_renew'",
            ['order' => $orderId, 'line' => $lineNo],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }

        return new RenewalLine(
            Row::string($row, 'order_id'),
            Row::int($row, 'line_no'),
            Row::string($row, 'account_id'),
            Row::string($row, 'line_domain'),
            Row::string($row, 'line_registrar'),
            Row::int($row, 'years'),
            Row::int($row, 'price_minor'),
            Currency::from(Row::string($row, 'currency')),
            Row::string($row, 'domain_id'),
            Row::string($row, 'domain_account_id'),
            Row::string($row, 'domain_name'),
            Row::string($row, 'domain_registrar'),
            Row::int($row, 'simulated') === 1,
            new \DateTimeImmutable(Row::string($row, 'expires_before'), new \DateTimeZone('UTC')),
            Row::int($row, 'recorded') > 0,
        );
    }

    public function record(RenewedDomain $renewal): void
    {
        // PV-146: the unique order line makes a second record a no-op; a plain INSERT (no UPDATE privilege, PV-T43).
        try {
            $this->connection->execute(
                'INSERT INTO domain_renewals (id, domain_id, order_id, line_no, years, expires_before, expires_at, simulated, renewed_at)
                 VALUES (:id, :domain, :order_id, :line_no, :years, :before, :expires, :simulated, :renewed)',
                [
                    'id' => $renewal->id,
                    'domain' => $renewal->domainId,
                    'order_id' => $renewal->orderId,
                    'line_no' => $renewal->lineNo,
                    'years' => $renewal->years,
                    'before' => self::utc($renewal->expiresBefore),
                    'expires' => self::utc($renewal->expiresAt),
                    'simulated' => $renewal->simulated ? 1 : 0,
                    'renewed' => self::utc($renewal->renewedAt),
                ],
            );
        } catch (\RuntimeException $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_domain_renewals_line')) {
                    return;
                }
            }
            throw $e;
        }
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
