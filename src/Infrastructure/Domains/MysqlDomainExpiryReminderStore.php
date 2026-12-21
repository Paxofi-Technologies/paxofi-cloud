<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Expiry\DomainExpiryReminderStore;
use PaxofiCloud\Application\Domains\Expiry\ExpiringDomain;
use PaxofiCloud\Application\Extensions\ExtensionSettings;
use PaxofiCloud\Domain\Domains\ExpiryReminder;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Expiry reminders in MySQL (THREAT-MODEL-PROVISIONING.md §4.27). The query
 * mirrors ExpiryReminder::dueStage so that domains already reminded for their
 * current stage are left out and cannot crowd others out of the batch; the
 * application decides the stage again before anything is written (PV-226).
 * A reminder row is a plain INSERT (no UPDATE privilege); the unique key makes
 * a second one a no-op (PV-221).
 */
final readonly class MysqlDomainExpiryReminderStore implements DomainExpiryReminderStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    /** The current stage of a domain in `x`, as ExpiryReminder::dueStage (latest first). */
    private const string STAGE = "CASE
            WHEN :now_s0 >= x.expires_at THEN 'expired'
            WHEN :now_s1 >= DATE_SUB(x.expires_at, INTERVAL 1 DAY) THEN 'd1'
            WHEN :now_s7 >= DATE_SUB(x.expires_at, INTERVAL 7 DAY) THEN 'd7'
            WHEN :now_s30 >= DATE_SUB(x.expires_at, INTERVAL 30 DAY) THEN 'd30'
            ELSE 'd60' END";

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
    ) {
    }

    public function due(\DateTimeImmutable $now, int $limit): array
    {
        $at = self::utc($now);
        $rows = $this->repository->fetchAll(
            'SELECT x.id, x.name, x.expires_at, x.grace_days, idn.email, idn.full_name
             FROM (
                SELECT y.id, y.account_id, y.name, y.grace_days,
                    -- PV-305: an earlier day from a registrar read in the last 72 hours wins, kept at our time of day.
                    CASE WHEN g.code = \'found\' AND g.read_at >= DATE_SUB(:now_r, INTERVAL 72 HOUR) AND g.registry_expiry < DATE(y.ours)
                        THEN TIMESTAMP(g.registry_expiry, TIME(y.ours)) ELSE y.ours END AS expires_at
                FROM (
                SELECT d.id, d.account_id, d.name,
                    COALESCE((SELECT MAX(r.expires_at) FROM domain_renewals r WHERE r.domain_id = d.id), d.expires_at) AS ours,
                    COALESCE(es.grace_days, ' . ExtensionSettings::DEFAULT_GRACE_DAYS . ") AS grace_days
                FROM domains d
                LEFT JOIN domain_extension_settings es ON es.tld = SUBSTRING(d.name, LOCATE('.', d.name) + 1)
                -- PV-282: a domain that has left us is never reminded about or renewed.
                WHERE NOT EXISTS (SELECT 1 FROM domain_transfers_out tx WHERE tx.domain_id = d.id AND tx.left_at IS NOT NULL)
                ) y
                LEFT JOIN domain_registry_reads g ON g.domain_id = y.id
             ) x
             LEFT JOIN identities idn ON idn.id = (
                SELECT m.identity_id FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
                WHERE m.account_id = x.account_id AND m.role = 'owner' AND i2.status = 'active'
                ORDER BY m.created_at, m.identity_id LIMIT 1)
             WHERE x.expires_at <= DATE_ADD(:now_h, INTERVAL 60 DAY)
               AND DATE_ADD(x.expires_at, INTERVAL x.grace_days DAY) > :now_g
               AND NOT EXISTS (
                    SELECT 1 FROM order_lines rl JOIN orders o ON o.id = rl.order_id
                    WHERE rl.renews_domain_id = x.id AND o.account_id = x.account_id
                      AND o.status IN ('paid', 'fraud_review', 'fulfilling'))
               AND NOT EXISTS (
                    SELECT 1 FROM domain_expiry_reminders er
                    WHERE er.domain_id = x.id AND er.expires_at = x.expires_at AND er.stage = " . self::STAGE . ')
             ORDER BY x.expires_at, x.id LIMIT ' . max(1, min(500, $limit)),
            ['now_r' => $at, 'now_h' => $at, 'now_g' => $at, 'now_s0' => $at, 'now_s1' => $at, 'now_s7' => $at, 'now_s30' => $at],
        );

        $due = [];
        foreach ($rows as $row) {
            $email = $row['email'] ?? null;
            $name = $row['full_name'] ?? null;
            $due[] = new ExpiringDomain(
                Row::string($row, 'id'),
                Row::string($row, 'name'),
                new \DateTimeImmutable(Row::string($row, 'expires_at'), new \DateTimeZone('UTC')),
                Row::int($row, 'grace_days'),
                is_string($email) && $email !== '' ? $email : null,
                is_string($name) ? $name : '',
            );
        }

        return $due;
    }

    public function record(ExpiringDomain $domain, string $stage, \DateTimeImmutable $now, ?\Closure $email): bool
    {
        if (!ExpiryReminder::isStage($stage)) {
            throw new \InvalidArgumentException('Unknown expiry reminder stage.');
        }

        return (bool) $this->transactions->transaction(function () use ($domain, $stage, $now, $email): bool {
            try {
                $this->connection->execute(
                    'INSERT INTO domain_expiry_reminders (id, domain_id, expires_at, stage, emailed, sent_at)
                     VALUES (:id, :domain, :expires, :stage, :emailed, :sent)',
                    [
                        'id' => bin2hex(random_bytes(16)),
                        'domain' => $domain->domainId,
                        'expires' => self::utc($domain->expiresAt),
                        'stage' => $stage,
                        'emailed' => $email === null ? 0 : 1,
                        'sent' => self::utc($now),
                    ],
                );
            } catch (\RuntimeException $e) {
                if (self::duplicate($e)) {
                    return false;
                }
                throw $e;
            }
            if ($email !== null) {
                $email();
            }

            return true;
        });
    }

    private static function duplicate(\RuntimeException $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_domain_expiry_reminders_stage')) {
                return true;
            }
        }

        return false;
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
