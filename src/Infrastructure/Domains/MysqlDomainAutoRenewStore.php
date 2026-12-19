<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewCandidate;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewChoice;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewOutcome;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewStatus;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenewStore;
use PaxofiCloud\Application\Extensions\ExtensionSettings;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Auto-renew choices and runs in MySQL (THREAT-MODEL-PROVISIONING.md §4.29).
 * Choices are insert-only: the newest row per domain is the current choice
 * (PV-235). A run row is claimed with a plain INSERT whose unique key allows
 * one per domain, term and UTC day (PV-237), and finished once by a
 * conditional UPDATE. Every read is scoped by the domain's own account, so a
 * choice recorded under another account never counts.
 */
final readonly class MysqlDomainAutoRenewStore implements DomainAutoRenewStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    private const string ID = '/^[a-f0-9]{32}$/D';

    /** The current expiry of domain `d` (PV-146). */
    private const string EXPIRY = 'COALESCE((SELECT MAX(r.expires_at) FROM domain_renewals r WHERE r.domain_id = d.id), d.expires_at)';

    /** The newest choice row for domain `x` made under its own account, as current() reads it. */
    private const string LATEST_CHOICE = '(SELECT a2.id FROM domain_auto_renew a2 WHERE a2.domain_id = x.id AND a2.account_id = x.account_id ORDER BY a2.changed_at DESC, a2.id DESC LIMIT 1)';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
    ) {
    }

    public function current(string $domainId): ?AutoRenewChoice
    {
        $row = $this->repository->fetchAll(
            'SELECT a.enabled, a.actor_id, a.terms_version, a.changed_at
             FROM domain_auto_renew a JOIN domains d ON d.id = a.domain_id AND d.account_id = a.account_id
             WHERE a.domain_id = :domain
             ORDER BY a.changed_at DESC, a.id DESC LIMIT 1',
            ['domain' => $domainId],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }

        return new AutoRenewChoice(
            Row::int($row, 'enabled') === 1,
            Row::string($row, 'actor_id'),
            Row::string($row, 'terms_version'),
            self::time(Row::string($row, 'changed_at')),
        );
    }

    public function record(string $id, string $domainId, string $accountId, string $actorId, bool $enabled, string $termsVersion, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'INSERT INTO domain_auto_renew (id, domain_id, account_id, actor_id, enabled, terms_version, changed_at)
             VALUES (:id, :domain, :account, :actor, :enabled, :terms, :at)',
            [
                'id' => $id,
                'domain' => $domainId,
                'account' => $accountId,
                'actor' => $actorId,
                'enabled' => $enabled ? 1 : 0,
                'terms' => $termsVersion,
                'at' => self::utc($at),
            ],
        );
    }

    public function statuses(string $accountId, array $domainIds): array
    {
        $ids = array_values(array_unique(array_filter($domainIds, static fn (string $id): bool => preg_match(self::ID, $id) === 1)));
        if ($ids === []) {
            return [];
        }
        $parameters = ['account' => $accountId, 'choice_account' => $accountId, 'order_account' => $accountId];
        $placeholders = [];
        foreach ($ids as $i => $id) {
            $parameters['d' . $i] = $id;
            $placeholders[] = ':d' . $i;
        }
        $rows = $this->repository->fetchAll(
            'SELECT x.id, a.enabled, rr.outcome, rr.finished_at, o.number AS order_number
             FROM (SELECT d.id, d.account_id, ' . self::EXPIRY . ' AS expires_at FROM domains d
                   WHERE d.account_id = :account AND d.id IN (' . implode(', ', $placeholders) . ')) x
             LEFT JOIN domain_auto_renew a ON a.id = ' . self::LATEST_CHOICE . ' AND a.account_id = :choice_account
             LEFT JOIN domain_auto_renew_runs rr ON rr.id = (
                SELECT r2.id FROM domain_auto_renew_runs r2
                WHERE r2.domain_id = x.id AND r2.expires_at = x.expires_at AND r2.finished_at IS NOT NULL
                ORDER BY r2.finished_at DESC, r2.id DESC LIMIT 1)
             LEFT JOIN orders o ON o.id = rr.order_id AND o.account_id = :order_account',
            $parameters,
        );

        $statuses = [];
        foreach ($rows as $row) {
            $finished = $row['finished_at'] ?? null;
            $order = $row['order_number'] ?? null;
            $outcome = $row['outcome'] ?? null;
            $statuses[Row::string($row, 'id')] = new AutoRenewStatus(
                ($row['enabled'] ?? null) !== null && Row::int($row, 'enabled') === 1,
                is_string($outcome) ? $outcome : null,
                is_string($order) ? $order : null,
                is_string($finished) ? self::time($finished) : null,
            );
        }

        return $statuses;
    }

    public function due(\DateTimeImmutable $now, int $withinDays, int $limit): array
    {
        $at = self::utc($now);
        $rows = $this->repository->fetchAll(
            'SELECT x.id, x.account_id, x.name, x.expires_at, a.actor_id, a.terms_version, ai.status AS actor_status, idn.email, idn.full_name
             FROM (
                SELECT d.id, d.account_id, d.name, ' . self::EXPIRY . ' AS expires_at,
                    COALESCE(es.grace_days, ' . ExtensionSettings::DEFAULT_GRACE_DAYS . ") AS grace_days
                FROM domains d
                LEFT JOIN domain_extension_settings es ON es.tld = SUBSTRING(d.name, LOCATE('.', d.name) + 1)
                -- PV-282: a domain that has left us is never reminded about or renewed.
                WHERE NOT EXISTS (SELECT 1 FROM domain_transfers_out tx WHERE tx.domain_id = d.id AND tx.left_at IS NOT NULL)
             ) x
             JOIN domain_auto_renew a ON a.id = " . self::LATEST_CHOICE . "
             JOIN identities ai ON ai.id = a.actor_id
             LEFT JOIN identities idn ON idn.id = (
                SELECT m.identity_id FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
                WHERE m.account_id = x.account_id AND m.role = 'owner' AND i2.status = 'active'
                ORDER BY m.created_at, m.identity_id LIMIT 1)
             WHERE a.enabled = 1 AND a.account_id = x.account_id
               AND x.expires_at <= DATE_ADD(:now_h, INTERVAL " . max(1, min(60, $withinDays)) . " DAY)
               AND DATE_ADD(x.expires_at, INTERVAL x.grace_days DAY) > :now_g
               AND NOT EXISTS (
                    SELECT 1 FROM order_lines rl JOIN orders o ON o.id = rl.order_id
                    WHERE rl.renews_domain_id = x.id AND o.account_id = x.account_id
                      AND o.status IN ('pending_payment', 'paid', 'fraud_review', 'fulfilling'))
               AND NOT EXISTS (
                    SELECT 1 FROM domain_auto_renew_runs rr
                    WHERE rr.domain_id = x.id AND rr.expires_at = x.expires_at AND rr.run_date = :today)
             ORDER BY x.expires_at, x.id LIMIT " . max(1, min(500, $limit)),
            ['now_h' => $at, 'now_g' => $at, 'today' => self::day($now)],
        );

        $due = [];
        foreach ($rows as $row) {
            $email = $row['email'] ?? null;
            $name = $row['full_name'] ?? null;
            $due[] = new AutoRenewCandidate(
                Row::string($row, 'id'),
                Row::string($row, 'account_id'),
                Row::string($row, 'name'),
                self::time(Row::string($row, 'expires_at')),
                Row::string($row, 'actor_id'),
                ($row['actor_status'] ?? null) === 'active',
                Row::string($row, 'terms_version'),
                is_string($email) && $email !== '' ? $email : null,
                is_string($name) ? $name : '',
            );
        }

        return $due;
    }

    public function claim(string $domainId, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now): ?string
    {
        $id = bin2hex(random_bytes(16));
        try {
            $this->connection->execute(
                'INSERT INTO domain_auto_renew_runs (id, domain_id, expires_at, run_date, outcome, order_id, started_at, finished_at)
                 VALUES (:id, :domain, :expires, :day, :outcome, NULL, :at, NULL)',
                [
                    'id' => $id,
                    'domain' => $domainId,
                    'expires' => self::utc($expiresAt),
                    'day' => self::day($now),
                    'outcome' => AutoRenewOutcome::STARTED,
                    'at' => self::utc($now),
                ],
            );
        } catch (\RuntimeException $e) {
            if (self::duplicate($e)) {
                return null;
            }
            throw $e;
        }

        return $id;
    }

    public function finish(string $runId, string $outcome, ?string $orderId, \DateTimeImmutable $now, ?\Closure $email): void
    {
        if ($outcome === AutoRenewOutcome::STARTED || !in_array($outcome, AutoRenewOutcome::ALL, true)) {
            throw new \InvalidArgumentException('Unknown auto-renew outcome.');
        }
        $this->transactions->transaction(function () use ($runId, $outcome, $orderId, $now, $email): void {
            $changed = $this->connection->execute(
                "UPDATE domain_auto_renew_runs SET outcome = :outcome, order_id = :order, finished_at = :at
                 WHERE id = :id AND outcome = 'started' AND finished_at IS NULL",
                ['outcome' => $outcome, 'order' => $orderId, 'at' => self::utc($now), 'id' => $runId],
            );
            if ($changed === 1 && $email !== null) {
                $email();
            }
        });
    }

    public function hadOutcome(string $domainId, \DateTimeImmutable $expiresAt, string $outcome, string $exceptRunId): bool
    {
        return $this->repository->fetchAll(
            'SELECT 1 FROM domain_auto_renew_runs
             WHERE domain_id = :domain AND expires_at = :expires AND outcome = :outcome AND id <> :except LIMIT 1',
            ['domain' => $domainId, 'expires' => self::utc($expiresAt), 'outcome' => $outcome, 'except' => $exceptRunId],
        ) !== [];
    }

    private static function duplicate(\RuntimeException $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_domain_auto_renew_runs_day')) {
                return true;
            }
        }

        return false;
    }

    private static function time(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    private static function day(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
