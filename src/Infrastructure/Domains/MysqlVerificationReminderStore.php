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
 * sets to when it completed, or, if later, when a contact change that gave
 * the registrant a new address completed (§4.38). The newest succeeded
 * contact change also gives the registrant's address and name. The query mirrors
 * RegistrantVerificationReminders::dueStage so domains already reminded for
 * their current stage are left out; the application decides the stage again.
 * Reminders stop once the daily sync reads the registrant's verification as
 * confirmed since that start (PV-331).
 * A reminder row is a plain INSERT; the unique key makes a second a no-op.
 */
final readonly class MysqlVerificationReminderStore implements VerificationReminderStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    /**
     * When the registrar's 15 days started for the domain in `d`. A domain we
     * already held (ED-13) was registered before we knew it, so only a contact
     * change made here starts them.
     */
    public const string START = "GREATEST(CASE d.source WHEN 'existing' THEN TIMESTAMP('2000-01-01') ELSE d.registered_at END, COALESCE((SELECT MAX(cc.state_changed_at) FROM domain_contact_changes cc
        WHERE cc.domain_id = d.id AND cc.state = 'succeeded' AND cc.email_changed = 1), TIMESTAMP('2000-01-01')))";

    /**
     * PV-331: the daily sync read the registrant's verification as confirmed
     * since the 15 days last started, for the domain in `d`.
     */
    public const string CONFIRMED = 'EXISTS (SELECT 1 FROM domain_registry_reads vq WHERE vq.domain_id = d.id AND vq.verified = 1
        AND vq.verification_read_at >= ' . self::START . ')';

    /** The current stage of a domain in `d`, latest first. */
    private const string STAGE = "CASE WHEN :now_s7 >= DATE_ADD(" . self::START . ", INTERVAL 7 DAY) THEN 'd7' ELSE 'd1' END";

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
        private ContactVault $vault,
    ) {
    }

    public function due(\DateTimeImmutable $now, int $limit): array
    {
        $at = self::utc($now);
        $rows = $this->repository->fetchAll(
            'SELECT d.id, d.name, d.registrar, ' . self::START . " AS started_at, idn.email, idn.full_name,
                rc.change_id AS contact_change_id, rc.sealed
             FROM domains d
             LEFT JOIN identities idn ON idn.id = (
                SELECT m.identity_id FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
                WHERE m.account_id = d.account_id AND m.role = 'owner' AND i2.status = 'active'
                ORDER BY m.created_at, m.identity_id LIMIT 1)
             LEFT JOIN domain_registrant_contacts rc ON rc.change_id = (
                SELECT s2.id FROM domain_contact_changes s2 WHERE s2.domain_id = d.id AND s2.state = 'succeeded'
                ORDER BY s2.requested_at DESC, s2.id DESC LIMIT 1)
             WHERE " . self::START . ' <= DATE_SUB(:now_1, INTERVAL 1 DAY)
               AND ' . self::START . ' > DATE_SUB(:now_15, INTERVAL ' . RegistrantVerificationReminders::DEADLINE_DAYS . " DAY)
               AND d.name NOT LIKE '%.ng'
               AND NOT " . self::CONFIRMED . "
               AND NOT EXISTS (SELECT 1 FROM domain_transfers_out tx WHERE tx.domain_id = d.id AND tx.left_at IS NOT NULL)
               AND NOT EXISTS (
                    SELECT 1 FROM domain_verification_reminders vr
                    WHERE vr.domain_id = d.id AND vr.started_at = " . self::START . ' AND vr.stage = ' . self::STAGE . ')
             ORDER BY started_at, d.id LIMIT ' . max(1, min(500, $limit)),
            ['now_1' => $at, 'now_15' => $at, 'now_s7' => $at],
        );

        $due = [];
        foreach ($rows as $row) {
            $email = $row['email'] ?? null;
            $name = $row['full_name'] ?? null;
            // PV-391: a contact that does not open is left out; the account owner is still reminded.
            $registrant = is_string($row['sealed'] ?? null) ? $this->vault->open($row['sealed'], Row::string($row, 'contact_change_id')) : null;
            $due[] = new UnverifiedDomain(
                Row::string($row, 'id'),
                Row::string($row, 'name'),
                Row::string($row, 'registrar'),
                new \DateTimeImmutable(Row::string($row, 'started_at'), new \DateTimeZone('UTC')),
                is_string($email) && $email !== '' ? $email : null,
                is_string($name) ? $name : '',
                $registrant?->email,
                $registrant->fullName ?? '',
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
