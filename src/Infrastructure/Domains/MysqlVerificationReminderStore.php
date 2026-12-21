<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Verification\RegistrantVerificationReminders;
use PaxofiCloud\Application\Domains\Verification\UnverifiedDomain;
use PaxofiCloud\Application\Domains\Verification\VerificationReminderStore;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Registrant verification reminders in MySQL (THREAT-MODEL-PROVISIONING.md
 * PV-330). The start is the domain's `registered_at`, which a transfer in
 * sets to when it completed. The query mirrors
 * RegistrantVerificationReminders::dueStage so domains already reminded for
 * their current stage are left out; the application decides the stage again.
 * A reminder row is a plain INSERT; the unique key makes a second a no-op.
 */
final readonly class MysqlVerificationReminderStore implements VerificationReminderStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    /** The current stage of a domain in `d`, latest first. */
    private const string STAGE = "CASE WHEN :now_s7 >= DATE_ADD(d.registered_at, INTERVAL 7 DAY) THEN 'd7' ELSE 'd1' END";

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
            "SELECT d.id, d.name, d.registrar, d.registered_at, idn.email, idn.full_name
             FROM domains d
             LEFT JOIN identities idn ON idn.id = (
                SELECT m.identity_id FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
                WHERE m.account_id = d.account_id AND m.role = 'owner' AND i2.status = 'active'
                ORDER BY m.created_at, m.identity_id LIMIT 1)
             WHERE d.registered_at <= DATE_SUB(:now_1, INTERVAL 1 DAY)
               AND d.registered_at > DATE_SUB(:now_15, INTERVAL " . RegistrantVerificationReminders::DEADLINE_DAYS . " DAY)
               AND d.name NOT LIKE '%.ng'
               AND NOT EXISTS (SELECT 1 FROM domain_transfers_out tx WHERE tx.domain_id = d.id AND tx.left_at IS NOT NULL)
               AND NOT EXISTS (
                    SELECT 1 FROM domain_verification_reminders vr
                    WHERE vr.domain_id = d.id AND vr.started_at = d.registered_at AND vr.stage = " . self::STAGE . ')
             ORDER BY d.registered_at, d.id LIMIT ' . max(1, min(500, $limit)),
            ['now_1' => $at, 'now_15' => $at, 'now_s7' => $at],
        );

        $due = [];
        foreach ($rows as $row) {
            $email = $row['email'] ?? null;
            $name = $row['full_name'] ?? null;
            $due[] = new UnverifiedDomain(
                Row::string($row, 'id'),
                Row::string($row, 'name'),
                Row::string($row, 'registrar'),
                new \DateTimeImmutable(Row::string($row, 'registered_at'), new \DateTimeZone('UTC')),
                is_string($email) && $email !== '' ? $email : null,
                is_string($name) ? $name : '',
            );
        }

        return $due;
    }

    public function record(UnverifiedDomain $domain, string $stage, \DateTimeImmutable $now, ?\Closure $email): bool
    {
        if (!RegistrantVerificationReminders::isStage($stage)) {
            throw new \InvalidArgumentException('Unknown verification reminder stage.');
        }

        return (bool) $this->transactions->transaction(function () use ($domain, $stage, $now, $email): bool {
            try {
                $this->connection->execute(
                    'INSERT INTO domain_verification_reminders (id, domain_id, started_at, stage, emailed, sent_at)
                     VALUES (:id, :domain, :started, :stage, :emailed, :sent)',
                    [
                        'id' => bin2hex(random_bytes(16)),
                        'domain' => $domain->domainId,
                        'started' => self::utc($domain->startedAt),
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
            if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_domain_verification_reminders_stage')) {
                return true;
            }
        }

        return false;
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
