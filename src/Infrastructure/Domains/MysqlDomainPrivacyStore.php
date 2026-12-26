<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Contacts\ContactChangeView;
use PaxofiCloud\Application\Domains\NameServers\NameServerChangeView;
use PaxofiCloud\Application\Domains\NameServers\NameServerHosts;
use PaxofiCloud\Application\Domains\Privacy\ClaimedPrivacyChange;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Application\Domains\Privacy\NewPrivacyChange;
use PaxofiCloud\Application\Domains\Privacy\OpenRenewal;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Domains\Privacy\PrivacyChangeView;
use PaxofiCloud\Application\Domains\Privacy\PrivacyRequestResult;
use PaxofiCloud\Application\Domains\Privacy\ReclaimedPrivacyChange;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Application\Domains\Verification\RegistrantVerificationReminders;
use PaxofiCloud\Application\Domains\Verification\RegistrantVerificationView;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Registered domains and their WHOIS privacy changes in MySQL
 * (THREAT-MODEL-PROVISIONING.md PV-113 to PV-122). A request is checked and
 * written under the lock of the domain's own row, which works for a domain
 * without an order too (ED-16). Every state change is a
 * conditional update on the expected state and, for the worker, its lease.
 */
final readonly class MysqlDomainPrivacyStore implements DomainPrivacyStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    /** PV-331: when the registrar's 15 days for the registrant's email end. */
    private const string CONFIRM_BY = 'DATE_ADD(' . MysqlVerificationReminderStore::START . ', INTERVAL ' . RegistrantVerificationReminders::DEADLINE_DAYS . ' DAY)';

    /**
     * One domain with what PV-122 needs: the line's choice, the staff switch of
     * PV-108 (2), whether the extension offers privacy, the newest change and
     * the newest succeeded change.
     */
    private const string SELECT = "SELECT d.id, d.account_id, d.order_id, d.name, d.registrar, d.simulated, d.source,
            (SELECT MAX(da.finished_at) FROM domain_assignments da WHERE da.domain_id = d.id AND da.kind = 'link' AND da.state = 'done') AS staff_linked_at,
            COALESCE((SELECT MAX(r.expires_at) FROM domain_renewals r WHERE r.domain_id = d.id), d.expires_at) AS expires_at,
            COALESCE(es.grace_days, 30) AS grace_days,
            COALESCE(es.redemption_days, 30) AS redemption_days, rr.requested_at AS restore_requested_at,
            ro.id AS renewal_order_id, ro.number AS renewal_order_number, ri.number AS renewal_invoice_number,
            l.whois_privacy, p.order_id AS staff_private, COALESCE(es.privacy_offered, 1) AS privacy_offered,
            c.id AS change_id, c.privacy AS change_privacy, c.state AS change_state, c.last_code AS change_code, c.requested_at AS change_at,
            s.privacy AS succeeded_privacy,
            n.id AS ns_change_id, n.nameservers AS ns_change_hosts, n.state AS ns_change_state, n.last_code AS ns_change_code,
            n.requested_at AS ns_change_at, ns.nameservers AS ns_current,
            CASE WHEN g.code = 'found' AND g.read_at >= UTC_TIMESTAMP(6) - INTERVAL 72 HOUR THEN g.registry_expiry END AS registry_expiry,
            g.gone_at AS registry_gone_at,
            h.id AS hold_id, h.category AS hold_category, h.reason AS hold_reason, h.placed_by AS hold_placed_by, h.placed_at AS hold_placed_at,
            h.registrar_hold_by AS hold_registrar_hold_by, h.registrar_hold_at AS hold_registrar_hold_at,
            cc.id AS cc_id, cc.state AS cc_state, cc.last_code AS cc_code, cc.requested_at AS cc_at,
            CASE WHEN d.name LIKE '%.ng' THEN NULL
                WHEN " . MysqlVerificationReminderStore::CONFIRMED . " THEN 'confirmed'
                WHEN " . MysqlVerificationReminderStore::START . " = TIMESTAMP('2000-01-01') THEN NULL
                WHEN UTC_TIMESTAMP(6) < " . self::CONFIRM_BY . " THEN 'waiting'
                WHEN g.verified = 0 AND g.verification_read_at >= " . MysqlVerificationReminderStore::START . " THEN 'not_confirmed'
            END AS verification, " . self::CONFIRM_BY . " AS verification_by,
            (SELECT lk.kind FROM domain_lock_requests lk WHERE lk.id = (" . MysqlDomainLocks::LATEST_LOCK . ")) AS lock_kind,
            (SELECT lo.kind FROM domain_lock_requests lo WHERE lo.domain_id = d.id AND lo.kind IN ('lock', 'unlock') AND lo.state IN " . MysqlDomainLocks::OPEN . "
             ORDER BY lo.requested_at DESC LIMIT 1) AS lock_open
        FROM domains d
        LEFT JOIN domain_registry_reads g ON g.domain_id = d.id
        LEFT JOIN domain_abuse_holds h ON h.open_domain_id = d.id
        LEFT JOIN domain_contact_changes cc ON cc.id = (
            SELECT cc2.id FROM domain_contact_changes cc2 WHERE cc2.domain_id = d.id ORDER BY cc2.requested_at DESC, cc2.id DESC LIMIT 1)
        LEFT JOIN order_lines l ON l.order_id = d.order_id AND l.line_no = d.line_no
        LEFT JOIN order_line_privacy_changes p ON p.order_id = d.order_id AND p.line_no = d.line_no
        LEFT JOIN domain_extension_settings es ON es.tld = SUBSTRING(d.name, LOCATE('.', d.name) + 1)
        LEFT JOIN domain_privacy_changes c ON c.id = (
            SELECT c2.id FROM domain_privacy_changes c2 WHERE c2.domain_id = d.id ORDER BY c2.requested_at DESC, c2.id DESC LIMIT 1)
        LEFT JOIN domain_privacy_changes s ON s.id = (
            SELECT s2.id FROM domain_privacy_changes s2 WHERE s2.domain_id = d.id AND s2.state = 'succeeded'
            ORDER BY s2.requested_at DESC, s2.id DESC LIMIT 1)
        LEFT JOIN domain_nameserver_changes n ON n.id = (
            SELECT n2.id FROM domain_nameserver_changes n2 WHERE n2.domain_id = d.id ORDER BY n2.requested_at DESC, n2.id DESC LIMIT 1)
        LEFT JOIN domain_nameserver_changes ns ON ns.id = (
            SELECT ns2.id FROM domain_nameserver_changes ns2 WHERE ns2.domain_id = d.id AND ns2.state = 'succeeded'
            ORDER BY ns2.requested_at DESC, ns2.id DESC LIMIT 1)
        LEFT JOIN orders ro ON ro.id = (
            SELECT o2.id FROM order_lines rl JOIN orders o2 ON o2.id = rl.order_id
            WHERE rl.renews_domain_id = d.id AND o2.account_id = d.account_id
              AND o2.status IN ('pending_payment', 'paid', 'fraud_review', 'fulfilling')
            ORDER BY o2.placed_at DESC, o2.id DESC LIMIT 1)
        LEFT JOIN invoices ri ON ri.order_id = ro.id AND ri.account_id = ro.account_id
        LEFT JOIN domain_restore_requests rr ON rr.domain_id = d.id
            AND rr.expires_at = COALESCE((SELECT MAX(r3.expires_at) FROM domain_renewals r3 WHERE r3.domain_id = d.id), d.expires_at)";

    /** PV-282: the domain has not been transferred away from us. */
    private const string NOT_LEFT = 'NOT EXISTS (SELECT 1 FROM domain_transfers_out tx WHERE tx.domain_id = d.id AND tx.left_at IS NOT NULL)';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
    ) {
    }

    public function forAccount(string $accountId, int $limit, int $offset): array
    {
        return $this->domains(
            self::SELECT . ' WHERE d.account_id = :account AND ' . self::NOT_LEFT . ' ORDER BY d.registered_at DESC, d.id DESC LIMIT '
                . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset),
            ['account' => $accountId],
        );
    }

    public function find(?string $accountId, string $domainId): ?OwnedDomain
    {
        return $this->domain($accountId, $domainId);
    }

    public function forOrder(string $orderId): array
    {
        return $this->domains(self::SELECT . ' WHERE d.order_id = :order ORDER BY d.line_no', ['order' => $orderId]);
    }

    private const string LOCK_DOMAIN = 'SELECT d.id FROM domains d WHERE d.id = :id FOR UPDATE';

    private const string LOCK_OWN_DOMAIN = 'SELECT d.id FROM domains d WHERE d.id = :id AND d.account_id = :account FOR UPDATE';

    public function add(NewPrivacyChange $change, int $customerLimit, int $windowSeconds): PrivacyRequestResult
    {
        /** @var PrivacyRequestResult */
        return $this->transactions->transaction(function () use ($change, $customerLimit, $windowSeconds): PrivacyRequestResult {
            // PV-117: one request at a time per domain; the domain is read only after the lock is held.
            $locked = $change->accountId === null
                ? $this->repository->fetchAll(self::LOCK_DOMAIN, ['id' => $change->domainId])
                : $this->repository->fetchAll(self::LOCK_OWN_DOMAIN, ['id' => $change->domainId, 'account' => $change->accountId]);
            $domain = $locked === [] ? null : $this->domain($change->accountId, $change->domainId);
            if ($domain === null) {
                return new PrivacyRequestResult(PrivacyRequestResult::NOT_FOUND);
            }
            $result = static fn (string $r, int $retryAfter = 0): PrivacyRequestResult => new PrivacyRequestResult($r, null, $domain->accountId, $domain->orderId, $retryAfter);
            // PV-336: no privacy change, by anyone, while the domain is on abuse hold.
            if ($domain->abuseHold !== null) {
                return $result(PrivacyRequestResult::SUSPENDED);
            }
            if ($domain->unchangeable !== null) {
                return $result(PrivacyRequestResult::UNAVAILABLE);
            }
            if ($domain->changeOpen()) {
                return $result(PrivacyRequestResult::PENDING);
            }
            // ED-13: how a domain we already held is shown is not known until it is changed here once.
            if ($domain->privacyKnown && $domain->privacy === $change->privacy) {
                return $result(PrivacyRequestResult::UNCHANGED);
            }
            $at = self::utc($change->now);
            if ($change->requestedBy === NewPrivacyChange::CUSTOMER) {
                $since = self::utc($change->now->modify('-' . $windowSeconds . ' seconds'));
                $recent = $this->repository->fetchAll(
                    "SELECT COUNT(*) AS n, MIN(requested_at) AS oldest FROM domain_privacy_changes
                     WHERE domain_id = :id AND requested_by = 'customer' AND requested_at > :since",
                    ['id' => $domain->id, 'since' => $since],
                )[0] ?? [];
                if (Row::int($recent, 'n') >= $customerLimit) {
                    $oldest = self::time(Row::string($recent, 'oldest'));
                    $wait = $oldest->getTimestamp() + $windowSeconds - $change->now->getTimestamp();

                    return $result(PrivacyRequestResult::TOO_MANY, max(1, $wait));
                }
            }
            $id = bin2hex(random_bytes(16));
            $this->connection->execute(
                'INSERT INTO domain_privacy_changes (id, domain_id, account_id, privacy, requested_by, actor_id, reason, consent_at, requested_at,
                    state, attempts, next_attempt_at, state_changed_at)
                 VALUES (:id, :domain, :account, :privacy, :by, :actor, :reason, :consent, :at, :state, 0, :next, :changed)',
                [
                    'id' => $id,
                    'domain' => $domain->id,
                    'account' => $domain->accountId,
                    'privacy' => $change->privacy->value,
                    'by' => $change->requestedBy,
                    'actor' => $change->actorId,
                    'reason' => $change->reason,
                    'consent' => $change->consentAt === null ? null : self::utc($change->consentAt),
                    'at' => $at,
                    'state' => JobState::Queued->value,
                    'next' => $at,
                    'changed' => $at,
                ],
            );

            return new PrivacyRequestResult(PrivacyRequestResult::ADDED, $id, $domain->accountId, $domain->orderId);
        });
    }

    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array
    {
        /** @var list<ReclaimedPrivacyChange> */
        return $this->transactions->transaction(function () use ($now, $maxAttempts): array {
            $at = self::utc($now);
            $reclaimed = [];
            foreach ($this->repository->fetchAll(
                "SELECT c.id, c.attempts, d.account_id, COALESCE(d.order_id, d.id) AS order_id FROM domain_privacy_changes c JOIN domains d ON d.id = c.domain_id
                 WHERE c.state = 'running' AND c.lease_expires_at < :now
                 ORDER BY c.lease_expires_at, c.id LIMIT 50 FOR UPDATE OF c SKIP LOCKED",
                ['now' => $at],
            ) as $row) {
                // PV-118: a lost lease is retried; with no attempt left a person decides.
                $state = Row::int($row, 'attempts') >= $maxAttempts ? JobState::NeedsStaff : JobState::RetryWait;
                JobState::Running->to($state);
                $this->connection->execute(
                    "UPDATE domain_privacy_changes SET state = :state, last_code = 'worker_lost', next_attempt_at = :next,
                        lease_token = NULL, lease_expires_at = NULL, state_changed_at = :at
                     WHERE id = :id AND state = 'running'",
                    ['state' => $state->value, 'next' => $state === JobState::RetryWait ? $at : null, 'at' => $at, 'id' => Row::string($row, 'id')],
                );
                $reclaimed[] = new ReclaimedPrivacyChange(
                    Row::string($row, 'id'),
                    Row::string($row, 'account_id'),
                    Row::string($row, 'order_id'),
                    $state === JobState::NeedsStaff,
                );
            }

            return $reclaimed;
        });
    }

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedPrivacyChange
    {
        /** @var ?ClaimedPrivacyChange */
        return $this->transactions->transaction(function () use ($now, $leaseSeconds): ?ClaimedPrivacyChange {
            $at = self::utc($now);
            $row = $this->repository->fetchAll(
                "SELECT c.id, c.domain_id, c.privacy, c.state, c.attempts, d.account_id, COALESCE(d.order_id, d.id) AS order_id, d.name, d.registrar, d.simulated,
                    (SELECT idn.email FROM account_members m JOIN identities idn ON idn.id = m.identity_id
                     WHERE m.account_id = d.account_id AND m.role = 'owner' ORDER BY m.created_at, idn.id LIMIT 1) AS owner_email
                 FROM domain_privacy_changes c JOIN domains d ON d.id = c.domain_id
                 WHERE c.state IN ('queued', 'retry_wait') AND c.next_attempt_at <= :now
                 ORDER BY c.next_attempt_at, c.id LIMIT 1 FOR UPDATE OF c SKIP LOCKED",
                ['now' => $at],
            )[0] ?? null;
            if ($row === null) {
                return null;
            }
            JobState::from(Row::string($row, 'state'))->to(JobState::Running);
            $token = bin2hex(random_bytes(16));
            $attempt = Row::int($row, 'attempts') + 1;
            $this->connection->execute(
                "UPDATE domain_privacy_changes SET state = 'running', attempts = :attempts, lease_token = :token, lease_expires_at = :until,
                    next_attempt_at = NULL, state_changed_at = :at
                 WHERE id = :id AND state IN ('queued', 'retry_wait')",
                [
                    'attempts' => $attempt,
                    'token' => $token,
                    'until' => self::utc($now->modify('+' . max(1, $leaseSeconds) . ' seconds')),
                    'at' => $at,
                    'id' => Row::string($row, 'id'),
                ],
            );

            return new ClaimedPrivacyChange(
                Row::string($row, 'id'),
                Row::string($row, 'domain_id'),
                Row::string($row, 'account_id'),
                Row::string($row, 'order_id'),
                Row::string($row, 'name'),
                Row::string($row, 'registrar'),
                Row::int($row, 'simulated') === 1,
                WhoisPrivacy::from(Row::string($row, 'privacy')),
                $attempt,
                $token,
                is_string($row['owner_email'] ?? null) ? $row['owner_email'] : null,
            );
        });
    }

    public function finish(ClaimedPrivacyChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool
    {
        JobState::Running->to($state);
        if (($state === JobState::RetryWait) !== ($nextAttemptAt !== null)) {
            throw new \InvalidArgumentException('A retry needs its next attempt time, and only a retry has one.');
        }

        return $this->connection->execute(
            "UPDATE domain_privacy_changes SET state = :state, last_code = :code, next_attempt_at = :next,
                lease_token = NULL, lease_expires_at = NULL, state_changed_at = :at
             WHERE id = :id AND state = 'running' AND lease_token = :token",
            [
                'state' => $state->value,
                'code' => $code,
                'next' => $nextAttemptAt === null ? null : self::utc($nextAttemptAt),
                'at' => self::utc($now),
                'id' => $change->id,
                'token' => $change->leaseToken,
            ],
        ) === 1;
    }

    private function domain(?string $accountId, string $domainId): ?OwnedDomain
    {
        $params = ['id' => $domainId];
        $sql = self::SELECT . ' WHERE d.id = :id';
        if ($accountId !== null) {
            $params['account'] = $accountId;
            // PV-282: a domain that has left us is gone from every customer action; staff still see it on its order.
            $sql .= ' AND d.account_id = :account AND ' . self::NOT_LEFT;
        }

        return $this->domains($sql, $params)[0] ?? null;
    }

    /**
     * @param array<string, string> $params
     * @return list<OwnedDomain>
     */
    private function domains(string $sql, array $params): array
    {
        $domains = [];
        foreach ($this->repository->fetchAll($sql, $params) as $row) {
            $domains[] = self::owned($row);
        }

        return $domains;
    }

    /** @param array<string, mixed> $row */
    private static function owned(array $row): OwnedDomain
    {
        $name = Row::string($row, 'name');
        $dot = strpos($name, '.');
        $tld = $dot === false ? $name : substr($name, $dot + 1);
        $registrar = Row::string($row, 'registrar');
        $succeeded = self::optional($row, 'succeeded_privacy');
        $existing = Row::string($row, 'source') === OwnedDomain::EXISTING;
        // PV-122: the registry first, then the newest succeeded change, then what registration sent.
        $privacy = match (true) {
            WhoisPrivacy::byRegistry($tld) => WhoisPrivacy::Private,
            $succeeded !== null => WhoisPrivacy::from($succeeded),
            self::optional($row, 'staff_private') !== null => WhoisPrivacy::Private,
            default => WhoisPrivacy::ofStored(self::optional($row, 'whois_privacy')),
        };
        $changeId = self::optional($row, 'change_id');
        $latest = $changeId === null ? null : new PrivacyChangeView(
            $changeId,
            WhoisPrivacy::from(Row::string($row, 'change_privacy')),
            JobState::from(Row::string($row, 'change_state')),
            self::optional($row, 'change_code'),
            self::time(Row::string($row, 'change_at')),
        );
        $nsChangeId = self::optional($row, 'ns_change_id');
        $nsCurrent = self::optional($row, 'ns_current');
        $restoreAt = self::optional($row, 'restore_requested_at');

        return new OwnedDomain(
            Row::string($row, 'id'),
            Row::string($row, 'account_id'),
            self::optional($row, 'order_id'),
            $name,
            $registrar,
            Row::int($row, 'simulated') === 1,
            self::time(Row::string($row, 'expires_at')),
            $privacy,
            WhoisPrivacy::unchangeableReason($registrar, $tld, Row::int($row, 'privacy_offered') === 1),
            $latest,
            Row::int($row, 'grace_days'),
            self::optional($row, 'renewal_order_id') === null ? null : new OpenRenewal(
                Row::string($row, 'renewal_order_id'),
                Row::string($row, 'renewal_order_number'),
                Row::string($row, 'renewal_invoice_number'),
            ),
            $nsCurrent === null ? null : NameServerHosts::split($nsCurrent),
            $nsChangeId === null ? null : new NameServerChangeView(
                $nsChangeId,
                NameServerHosts::split(Row::string($row, 'ns_change_hosts')),
                JobState::from(Row::string($row, 'ns_change_state')),
                self::optional($row, 'ns_change_code'),
                self::time(Row::string($row, 'ns_change_at')),
            ),
            NameServerHosts::unchangeableReason($registrar),
            Row::int($row, 'redemption_days'),
            $restoreAt === null ? null : self::time($restoreAt),
            ($registry = self::optional($row, 'registry_expiry')) === null ? null : self::time($registry),
            self::optional($row, 'registry_gone_at') !== null,
            self::optional($row, 'hold_id') === null ? null : MysqlDomainAbuseHoldStore::view($row, 'hold_'),
            ($ccId = self::optional($row, 'cc_id')) === null ? null : new ContactChangeView(
                $ccId,
                JobState::from(Row::string($row, 'cc_state')),
                self::optional($row, 'cc_code'),
                self::time(Row::string($row, 'cc_at')),
            ),
            RegistrantVerificationView::of(self::optional($row, 'verification'), self::time(Row::string($row, 'verification_by'))),
            $existing,
            ($linkedAt = self::optional($row, 'staff_linked_at')) === null ? null : self::time($linkedAt),
            !$existing || WhoisPrivacy::byRegistry($tld) || $succeeded !== null,
            self::optional($row, 'lock_kind'),
            self::optional($row, 'lock_open'),
        );
    }

    /** @param array<string, mixed> $row */
    private static function optional(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function time(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
