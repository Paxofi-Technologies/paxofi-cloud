<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Contacts\ClaimedContactChange;
use PaxofiCloud\Application\Domains\Contacts\ContactChangeRequestResult;
use PaxofiCloud\Application\Domains\Contacts\ContactChangeView;
use PaxofiCloud\Application\Domains\Contacts\DomainContact;
use PaxofiCloud\Application\Domains\Contacts\DomainContacts;
use PaxofiCloud\Application\Domains\Contacts\DomainContactState;
use PaxofiCloud\Application\Domains\Contacts\DomainContactStore;
use PaxofiCloud\Application\Domains\Contacts\NewContactChange;
use PaxofiCloud\Application\Domains\Contacts\ReclaimedContactChange;
use PaxofiCloud\Application\Domains\Existing\StaffLink;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Registrant contact changes in MySQL (THREAT-MODEL-PROVISIONING.md PV-322
 * to PV-327). A request is checked and written under the lock of the
 * domain's own row, as name server changes are. The job row carries no
 * contact: the contact is written once to `domain_registrant_contacts`
 * with the job's id, in the same transaction (PV-327). Every state change
 * is a conditional update on the expected state and, for the worker, its lease.
 */
final readonly class MysqlDomainContactStore implements DomainContactStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    private const string LOCK_OWN_DOMAIN = 'SELECT d.id FROM domains d WHERE d.id = :id AND d.account_id = :account FOR UPDATE';

    private const string CONTACT_COLUMNS = 'full_name, company, email, phone, address_line1, address_line2, city, region, postcode, country';

    /**
     * The domain, its open abuse hold, its newest change, the contact of its
     * newest succeeded change and, for a domain never changed here, the
     * invoice contact of its registration with the owner's current address (PV-17).
     */
    private const string STATE = "SELECT d.id, d.name, d.registrar, d.simulated, h.id AS hold_id,
            (SELECT MAX(da.finished_at) FROM domain_assignments da WHERE da.domain_id = d.id AND da.kind = 'link' AND da.state = 'done') AS staff_linked_at,
            c.id AS change_id, c.state AS change_state, c.last_code AS change_code, c.requested_at AS change_at,
            rc.full_name, rc.company, rc.email, rc.phone, rc.address_line1, rc.address_line2, rc.city, rc.region, rc.postcode, rc.country,
            i.bill_to_name, i.bill_to_company, i.bill_to_line1, i.bill_to_line2, i.bill_to_city, i.bill_to_region, i.bill_to_postcode,
            i.bill_to_country, i.bill_to_phone, idn.email AS owner_email
        FROM domains d
        LEFT JOIN domain_abuse_holds h ON h.open_domain_id = d.id
        LEFT JOIN domain_contact_changes c ON c.id = (
            SELECT c2.id FROM domain_contact_changes c2 WHERE c2.domain_id = d.id ORDER BY c2.requested_at DESC, c2.id DESC LIMIT 1)
        LEFT JOIN domain_registrant_contacts rc ON rc.change_id = (
            SELECT s2.id FROM domain_contact_changes s2 WHERE s2.domain_id = d.id AND s2.state = 'succeeded'
            ORDER BY s2.requested_at DESC, s2.id DESC LIMIT 1)
        LEFT JOIN invoices i ON i.order_id = d.order_id AND i.account_id = d.account_id
        LEFT JOIN identities idn ON idn.id = (
            SELECT m.identity_id FROM account_members m JOIN identities i2 ON i2.id = m.identity_id
            WHERE m.account_id = d.account_id AND m.role = 'owner' AND i2.status = 'active'
            ORDER BY m.created_at, m.identity_id LIMIT 1)
        WHERE d.id = :id AND d.account_id = :account
          AND NOT EXISTS (SELECT 1 FROM domain_transfers_out tx WHERE tx.domain_id = d.id AND tx.left_at IS NOT NULL)";

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
    ) {
    }

    public function state(string $accountId, string $domainId): ?DomainContactState
    {
        $row = $this->repository->fetchAll(self::STATE, ['id' => $domainId, 'account' => $accountId])[0] ?? null;
        if ($row === null) {
            return null;
        }
        $changeId = $row['change_id'] ?? null;
        $change = is_string($changeId) ? new ContactChangeView(
            $changeId,
            JobState::from(Row::string($row, 'change_state')),
            self::nullable($row, 'change_code'),
            self::time(Row::string($row, 'change_at')),
        ) : null;
        $changed = is_string($row['full_name'] ?? null);
        $contact = $changed ? self::changed($row) : self::invoice($row);
        $linkedAt = self::nullable($row, 'staff_linked_at');

        return new DomainContactState(
            Row::string($row, 'id'),
            Row::string($row, 'name'),
            Row::string($row, 'registrar'),
            Row::int($row, 'simulated') === 1,
            $contact,
            !$changed && $contact !== null,
            $change,
            is_string($row['hold_id'] ?? null),
            $linkedAt === null ? null : self::time($linkedAt),
        );
    }

    public function add(NewContactChange $change, int $limit, int $windowSeconds): ContactChangeRequestResult
    {
        /** @var ContactChangeRequestResult */
        return $this->transactions->transaction(function () use ($change, $limit, $windowSeconds): ContactChangeRequestResult {
            // One request at a time per domain; the domain is read only after the lock is held.
            $locked = $this->repository->fetchAll(self::LOCK_OWN_DOMAIN, ['id' => $change->domainId, 'account' => $change->accountId]);
            $state = $locked === [] ? null : $this->state($change->accountId, $change->domainId);
            if ($state === null) {
                return new ContactChangeRequestResult(ContactChangeRequestResult::NOT_FOUND);
            }
            // PV-336: nothing changes while the domain is on abuse hold.
            if ($state->onHold) {
                return new ContactChangeRequestResult(ContactChangeRequestResult::SUSPENDED);
            }
            if (StaffLink::holds($state->staffLinkedAt, $change->now)) {
                return new ContactChangeRequestResult(ContactChangeRequestResult::RECENTLY_LINKED);
            }
            // PV-328, PV-329: a confirmed call for this registrar, and not a .ng name.
            if (DomainContacts::isNg($state->name) || !in_array(DomainContacts::key($state->registrar, $state->simulated), $change->available, true)) {
                return new ContactChangeRequestResult(ContactChangeRequestResult::UNAVAILABLE);
            }
            if ($state->change?->isOpen() ?? false) {
                return new ContactChangeRequestResult(ContactChangeRequestResult::PENDING);
            }
            if ($change->contact->same($state->contact)) {
                return new ContactChangeRequestResult(ContactChangeRequestResult::UNCHANGED);
            }
            $since = self::utc($change->now->modify('-' . $windowSeconds . ' seconds'));
            $recent = $this->repository->fetchAll(
                'SELECT COUNT(*) AS n, MIN(requested_at) AS oldest FROM domain_contact_changes WHERE domain_id = :id AND requested_at > :since',
                ['id' => $state->domainId, 'since' => $since],
            )[0] ?? [];
            if (Row::int($recent, 'n') >= $limit) {
                $oldest = self::time(Row::string($recent, 'oldest'));

                return new ContactChangeRequestResult(ContactChangeRequestResult::TOO_MANY, null, max(1, $oldest->getTimestamp() + $windowSeconds - $change->now->getTimestamp()));
            }
            $id = bin2hex(random_bytes(16));
            $at = self::utc($change->now);
            $emailChanged = $change->contact->emailDiffers($state->contact);
            $this->connection->execute(
                'INSERT INTO domain_contact_changes (id, domain_id, account_id, actor_id, email_changed, requested_at,
                    state, attempts, next_attempt_at, state_changed_at)
                 VALUES (:id, :domain, :account, :actor, :email_changed, :at, :state, 0, :next, :changed)',
                [
                    'id' => $id,
                    'domain' => $state->domainId,
                    'account' => $change->accountId,
                    'actor' => $change->actorId,
                    'email_changed' => $emailChanged ? 1 : 0,
                    'at' => $at,
                    'state' => JobState::Queued->value,
                    'next' => $at,
                    'changed' => $at,
                ],
            );
            $c = $change->contact;
            $this->connection->execute(
                'INSERT INTO domain_registrant_contacts (change_id, domain_id, account_id, ' . self::CONTACT_COLUMNS . ', created_at)
                 VALUES (:change, :domain, :account, :full_name, :company, :email, :phone, :line1, :line2, :city, :region, :postcode, :country, :at)',
                [
                    'change' => $id,
                    'domain' => $state->domainId,
                    'account' => $change->accountId,
                    'full_name' => $c->fullName,
                    'company' => $c->company,
                    'email' => $c->email,
                    'phone' => $c->phone,
                    'line1' => $c->addressLine1,
                    'line2' => $c->addressLine2,
                    'city' => $c->city,
                    'region' => $c->region,
                    'postcode' => $c->postcode,
                    'country' => $c->country,
                    'at' => $at,
                ],
            );

            return new ContactChangeRequestResult(ContactChangeRequestResult::ADDED, $id, 0, $emailChanged);
        });
    }

    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array
    {
        /** @var list<ReclaimedContactChange> */
        return $this->transactions->transaction(function () use ($now, $maxAttempts): array {
            $at = self::utc($now);
            $reclaimed = [];
            foreach ($this->repository->fetchAll(
                "SELECT c.id, c.attempts, d.account_id, COALESCE(d.order_id, d.id) AS order_id FROM domain_contact_changes c JOIN domains d ON d.id = c.domain_id
                 WHERE c.state = 'running' AND c.lease_expires_at < :now
                 ORDER BY c.lease_expires_at, c.id LIMIT 50 FOR UPDATE OF c SKIP LOCKED",
                ['now' => $at],
            ) as $row) {
                // A lost lease is retried; with no attempt left a person decides.
                $state = Row::int($row, 'attempts') >= $maxAttempts ? JobState::NeedsStaff : JobState::RetryWait;
                JobState::Running->to($state);
                $this->connection->execute(
                    "UPDATE domain_contact_changes SET state = :state, last_code = 'worker_lost', next_attempt_at = :next,
                        lease_token = NULL, lease_expires_at = NULL, state_changed_at = :at
                     WHERE id = :id AND state = 'running'",
                    ['state' => $state->value, 'next' => $state === JobState::RetryWait ? $at : null, 'at' => $at, 'id' => Row::string($row, 'id')],
                );
                $reclaimed[] = new ReclaimedContactChange(
                    Row::string($row, 'id'),
                    Row::string($row, 'account_id'),
                    Row::string($row, 'order_id'),
                    $state === JobState::NeedsStaff,
                );
            }

            return $reclaimed;
        });
    }

    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedContactChange
    {
        /** @var ?ClaimedContactChange */
        return $this->transactions->transaction(function () use ($now, $leaseSeconds): ?ClaimedContactChange {
            $at = self::utc($now);
            $row = $this->repository->fetchAll(
                "SELECT c.id, c.domain_id, c.state, c.attempts, d.account_id, COALESCE(d.order_id, d.id) AS order_id, d.name, d.registrar, d.simulated,
                    rc.full_name, rc.company, rc.email, rc.phone, rc.address_line1, rc.address_line2, rc.city, rc.region, rc.postcode, rc.country
                 FROM domain_contact_changes c JOIN domains d ON d.id = c.domain_id JOIN domain_registrant_contacts rc ON rc.change_id = c.id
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
                "UPDATE domain_contact_changes SET state = 'running', attempts = :attempts, lease_token = :token, lease_expires_at = :until,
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

            return new ClaimedContactChange(
                Row::string($row, 'id'),
                Row::string($row, 'domain_id'),
                Row::string($row, 'account_id'),
                Row::string($row, 'order_id'),
                Row::string($row, 'name'),
                Row::string($row, 'registrar'),
                Row::int($row, 'simulated') === 1,
                self::changed($row),
                $attempt,
                $token,
            );
        });
    }

    public function finish(ClaimedContactChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool
    {
        JobState::Running->to($state);
        if (($state === JobState::RetryWait) !== ($nextAttemptAt !== null)) {
            throw new \InvalidArgumentException('A retry needs its next attempt time, and only a retry has one.');
        }

        return $this->connection->execute(
            "UPDATE domain_contact_changes SET state = :state, last_code = :code, next_attempt_at = :next,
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

    /** @param array<string, mixed> $row */
    private static function changed(array $row): DomainContact
    {
        return DomainContact::stored(
            Row::string($row, 'full_name'),
            self::nullable($row, 'company'),
            Row::string($row, 'email'),
            Row::string($row, 'phone'),
            Row::string($row, 'address_line1'),
            self::nullable($row, 'address_line2'),
            Row::string($row, 'city'),
            Row::string($row, 'region'),
            Row::string($row, 'postcode'),
            Row::string($row, 'country'),
        );
    }

    /**
     * PV-17: the invoice bill-to of the registration, with the owner's current address. Null when
     * the order has no invoice or no owner, which the page shows as an empty form.
     *
     * @param array<string, mixed> $row
     */
    private static function invoice(array $row): ?DomainContact
    {
        $name = $row['bill_to_name'] ?? null;
        $email = $row['owner_email'] ?? null;
        if (!is_string($name) || !is_string($email)) {
            return null;
        }

        return DomainContact::stored(
            $name,
            self::nullable($row, 'bill_to_company'),
            $email,
            Row::string($row, 'bill_to_phone'),
            Row::string($row, 'bill_to_line1'),
            self::nullable($row, 'bill_to_line2'),
            Row::string($row, 'bill_to_city'),
            Row::string($row, 'bill_to_region'),
            self::nullable($row, 'bill_to_postcode') ?? '',
            Row::string($row, 'bill_to_country'),
        );
    }

    /** @param array<string, mixed> $row */
    private static function nullable(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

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
