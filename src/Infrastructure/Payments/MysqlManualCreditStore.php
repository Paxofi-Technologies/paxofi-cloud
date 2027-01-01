<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\Ledger;
use PaxofiCloud\Application\Contracts\ManualCreditStore;
use PaxofiCloud\Application\Payments\ManualCredits\ManualCreditChange;
use PaxofiCloud\Application\Payments\ManualCredits\ManualCreditRefused;
use PaxofiCloud\Application\Payments\ManualCredits\NewManualCredit;
use PaxofiCloud\Domain\Ledger\EntryKind;
use PaxofiCloud\Domain\Ledger\Postings;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Manual bank credits in MySQL (THREAT-MODEL-PAYMENTS.md §22). Lock order: the
 * account (AR-3), then the manual credit row. Each step re-reads the row under
 * that lock, so a stage is decided once and by the right member.
 *
 * @phpstan-import-type ManualCreditRow from ManualCreditStore
 */
final readonly class MysqlManualCreditStore implements ManualCreditStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    private const string COLUMNS = 'id, number, account_id, amount_minor, currency, received_on, requested_by, state, reversal_requested_by';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
        private Ledger $ledger,
    ) {
    }

    public function request(NewManualCredit $credit): ManualCreditChange
    {
        if ($credit->amount->currency !== Currency::NGN) {
            throw new ManualCreditRefused(ManualCreditRefused::NOT_NAIRA);
        }

        /** @var ManualCreditChange */
        return $this->transactions->transaction(function () use ($credit): ManualCreditChange {
            $this->lockAccount($credit->accountId);
            $this->naira($credit->accountId);
            // The year's number row is locked first, so requests are counted one at a time (MC-12).
            $number = sprintf('PXM-%s-%06d', $credit->requestedAt->format('Y'), $this->nextNumber((int) $credit->requestedAt->format('Y')));
            $waiting = Row::int($this->repository->fetchAll("SELECT COUNT(*) AS n FROM manual_credits WHERE state = 'pending_approval'")[0] ?? [], 'n');
            if ($waiting >= self::MAX_WAITING) {
                throw new ManualCreditRefused(ManualCreditRefused::TOO_MANY_WAITING);
            }
            if ($this->repository->fetchAll('SELECT id FROM manual_credits WHERE live_reference = :reference FOR UPDATE', ['reference' => $credit->bankReference]) !== []) {
                throw new ManualCreditRefused(ManualCreditRefused::REFERENCE_USED);
            }
            $at = self::utc($credit->requestedAt);
            try {
                $this->connection->execute(
                    "INSERT INTO manual_credits (id, number, account_id, amount_minor, currency, received_on, bank_reference, sender_name, receiving_last4, note, state, requested_by, requested_at, state_changed_at)
                     VALUES (:id, :number, :account, :amount, :currency, :received, :reference, :sender, :last4, :note, 'pending_approval', :by, :at, :changed)",
                    [
                        'id' => $credit->id,
                        'number' => $number,
                        'account' => $credit->accountId,
                        'amount' => $credit->amount->minorUnits,
                        'currency' => $credit->amount->currency->value,
                        'received' => $credit->receivedOn->format('Y-m-d'),
                        'reference' => $credit->bankReference,
                        'sender' => $credit->senderName,
                        'last4' => $credit->receivingLast4,
                        'note' => $credit->note,
                        'by' => $credit->requestedBy,
                        'at' => $at,
                        'changed' => $at,
                    ],
                );
            } catch (\RuntimeException $e) {
                throw self::duplicate($e) ? new ManualCreditRefused(ManualCreditRefused::REFERENCE_USED) : $e;
            }

            return new ManualCreditChange($credit->id, $number, $credit->accountId, $credit->amount, $credit->receivedOn);
        });
    }

    public function approve(string $id, string $staffId, string $note, string $entryId, \DateTimeImmutable $now): ManualCreditChange
    {
        return $this->step($id, function (array $row, ManualCreditChange $change) use ($id, $staffId, $note, $entryId, $now): void {
            self::stage($row, 'pending_approval');
            if (Row::string($row, 'requested_by') === $staffId) {
                throw new ManualCreditRefused(ManualCreditRefused::OWN_REQUEST);
            }
            $this->naira($change->accountId);
            $this->ledger->postInCurrentTransaction(Postings::manualCredit($entryId, $id, $change->accountId, $change->amount, $now));
            self::changed($this->connection->execute(
                "UPDATE manual_credits SET state = 'credited', decided_by = :by, decided_at = :at, decision_note = :note, entry_id = :entry, state_changed_at = :changed WHERE id = :id AND state = 'pending_approval'",
                ['by' => $staffId, 'at' => self::utc($now), 'note' => $note, 'entry' => $entryId, 'changed' => self::utc($now), 'id' => $id],
            ));
        });
    }

    public function reject(string $id, string $staffId, string $note, \DateTimeImmutable $now): ManualCreditChange
    {
        return $this->step($id, function (array $row) use ($id, $staffId, $note, $now): void {
            self::stage($row, 'pending_approval');
            if (Row::string($row, 'requested_by') === $staffId) {
                throw new ManualCreditRefused(ManualCreditRefused::OWN_REQUEST);
            }
            self::changed($this->connection->execute(
                "UPDATE manual_credits SET state = 'rejected', decided_by = :by, decided_at = :at, decision_note = :note, state_changed_at = :changed WHERE id = :id AND state = 'pending_approval'",
                ['by' => $staffId, 'at' => self::utc($now), 'note' => $note, 'changed' => self::utc($now), 'id' => $id],
            ));
        });
    }

    public function cancel(string $id, string $staffId, \DateTimeImmutable $now): ManualCreditChange
    {
        return $this->step($id, function (array $row) use ($id, $staffId, $now): void {
            self::stage($row, 'pending_approval');
            if (Row::string($row, 'requested_by') !== $staffId) {
                throw new ManualCreditRefused(ManualCreditRefused::NOT_YOURS);
            }
            self::changed($this->connection->execute(
                "UPDATE manual_credits SET state = 'cancelled', decided_by = :by, decided_at = :at, state_changed_at = :changed WHERE id = :id AND state = 'pending_approval'",
                ['by' => $staffId, 'at' => self::utc($now), 'changed' => self::utc($now), 'id' => $id],
            ));
        });
    }

    public function requestReversal(string $id, string $staffId, string $reason, string $note, \DateTimeImmutable $now): ManualCreditChange
    {
        return $this->step($id, function (array $row) use ($id, $staffId, $reason, $note, $now): void {
            self::stage($row, 'credited');
            self::changed($this->connection->execute(
                "UPDATE manual_credits SET state = 'reversal_pending', reversal_reason = :reason, reversal_note = :note, reversal_requested_by = :by, reversal_requested_at = :at, state_changed_at = :changed
                 WHERE id = :id AND state = 'credited'",
                ['reason' => $reason, 'note' => $note, 'by' => $staffId, 'at' => self::utc($now), 'changed' => self::utc($now), 'id' => $id],
            ));
        });
    }

    public function approveReversal(string $id, string $staffId, string $entryId, \DateTimeImmutable $now): ManualCreditChange
    {
        return $this->step($id, function (array $row, ManualCreditChange $change) use ($id, $staffId, $entryId, $now): void {
            self::stage($row, 'reversal_pending');
            if ($row['reversal_requested_by'] === $staffId) {
                throw new ManualCreditRefused(ManualCreditRefused::OWN_REQUEST);
            }
            // MC-7: the whole amount, only while it is still unspent (refunds on their way out count as spent).
            $balance = (new CreditAvailability($this->repository))->standing($change->accountId, $change->amount->currency)->balance;
            if ($balance < $change->amount->minorUnits) {
                throw new ManualCreditRefused(ManualCreditRefused::NOT_ENOUGH_CREDIT);
            }
            $entry = $this->ledger->entryForSource(EntryKind::ManualCredit->value . ':' . $id)
                ?? throw new \RuntimeException('A credited manual credit has no ledger entry.');
            $this->ledger->postInCurrentTransaction($entry->reversal($entryId, $now));
            self::changed($this->connection->execute(
                "UPDATE manual_credits SET state = 'reversed', reversal_decided_by = :by, reversal_decided_at = :at, reversal_entry_id = :entry, state_changed_at = :changed WHERE id = :id AND state = 'reversal_pending'",
                ['by' => $staffId, 'at' => self::utc($now), 'entry' => $entryId, 'changed' => self::utc($now), 'id' => $id],
            ));
        });
    }

    public function dropReversal(string $id, string $staffId, bool $byAsker, \DateTimeImmutable $now): ManualCreditChange
    {
        return $this->step($id, function (array $row) use ($id, $staffId, $byAsker, $now): void {
            self::stage($row, 'reversal_pending');
            $asker = $row['reversal_requested_by'] === $staffId;
            if ($byAsker && !$asker) {
                throw new ManualCreditRefused(ManualCreditRefused::NOT_YOURS);
            }
            if (!$byAsker && $asker) {
                throw new ManualCreditRefused(ManualCreditRefused::OWN_REQUEST);
            }
            // The credit stays added; the audit trail keeps who asked and why.
            self::changed($this->connection->execute(
                "UPDATE manual_credits SET state = 'credited', reversal_reason = NULL, reversal_note = NULL, reversal_requested_by = NULL, reversal_requested_at = NULL, state_changed_at = :changed
                 WHERE id = :id AND state = 'reversal_pending'",
                ['changed' => self::utc($now), 'id' => $id],
            ));
        });
    }

    public function recent(int $limit): array
    {
        $rows = $this->repository->fetchAll(
            "SELECT m.*, a.name AS account_name,
                    (SELECT i.full_name FROM account_members am JOIN identities i ON i.id = am.identity_id
                     WHERE am.account_id = m.account_id AND am.role = 'owner' ORDER BY am.created_at, am.identity_id LIMIT 1) AS owner_name,
                    (SELECT i.email FROM account_members am JOIN identities i ON i.id = am.identity_id
                     WHERE am.account_id = m.account_id AND am.role = 'owner' ORDER BY am.created_at, am.identity_id LIMIT 1) AS owner_email,
                    rq.full_name AS requested_by_name, dc.full_name AS decided_by_name,
                    rr.full_name AS reversal_requested_by_name, rd.full_name AS reversal_decided_by_name
             FROM manual_credits m
             JOIN accounts a ON a.id = m.account_id
             JOIN staff_members rq ON rq.id = m.requested_by
             LEFT JOIN staff_members dc ON dc.id = m.decided_by
             LEFT JOIN staff_members rr ON rr.id = m.reversal_requested_by
             LEFT JOIN staff_members rd ON rd.id = m.reversal_decided_by
             ORDER BY m.state IN ('pending_approval', 'reversal_pending') DESC, m.requested_at DESC, m.id
             LIMIT " . max(1, min(200, $limit)),
        );

        return array_map(static fn (array $row): array => [
            'id' => Row::string($row, 'id'),
            'number' => Row::string($row, 'number'),
            'account_id' => Row::string($row, 'account_id'),
            'account_name' => self::text($row, 'account_name'),
            'owner_name' => self::text($row, 'owner_name'),
            'owner_email' => self::text($row, 'owner_email'),
            'amount_minor' => Row::int($row, 'amount_minor'),
            'currency' => Row::string($row, 'currency'),
            'received_on' => Row::string($row, 'received_on'),
            'bank_reference' => Row::string($row, 'bank_reference'),
            'sender_name' => Row::string($row, 'sender_name'),
            'receiving_last4' => Row::string($row, 'receiving_last4'),
            'note' => Row::string($row, 'note'),
            'state' => Row::string($row, 'state'),
            'requested_by' => Row::string($row, 'requested_by'),
            'requested_by_name' => self::text($row, 'requested_by_name'),
            'requested_at' => self::iso($row, 'requested_at') ?? '',
            'decided_by_name' => self::text($row, 'decided_by_name'),
            'decided_at' => self::iso($row, 'decided_at'),
            'decision_note' => self::text($row, 'decision_note'),
            'reversal_reason' => self::text($row, 'reversal_reason'),
            'reversal_note' => self::text($row, 'reversal_note'),
            'reversal_requested_by' => self::text($row, 'reversal_requested_by'),
            'reversal_requested_by_name' => self::text($row, 'reversal_requested_by_name'),
            'reversal_requested_at' => self::iso($row, 'reversal_requested_at'),
            'reversal_decided_by_name' => self::text($row, 'reversal_decided_by_name'),
            'reversal_decided_at' => self::iso($row, 'reversal_decided_at'),
        ], $rows);
    }

    public function owner(string $accountId): ?array
    {
        $row = $this->repository->fetchAll(
            "SELECT i.full_name, i.email FROM account_members m JOIN identities i ON i.id = m.identity_id
             WHERE m.account_id = :account AND m.role = 'owner' ORDER BY m.created_at, m.identity_id LIMIT 1",
            ['account' => $accountId],
        )[0] ?? null;

        return $row === null ? null : ['name' => Row::string($row, 'full_name'), 'email' => Row::string($row, 'email')];
    }

    /**
     * One step on one row: the account is locked first, then the row, and the
     * step sees the row as it is now.
     *
     * @param \Closure(array<string, mixed>, ManualCreditChange): void $step
     * @throws ManualCreditRefused
     */
    private function step(string $id, \Closure $step): ManualCreditChange
    {
        $first = $this->repository->fetchAll('SELECT account_id FROM manual_credits WHERE id = :id', ['id' => $id])[0]
            ?? throw new ManualCreditRefused(ManualCreditRefused::NOT_FOUND);

        /** @var ManualCreditChange */
        return $this->transactions->transaction(function () use ($id, $first, $step): ManualCreditChange {
            $this->lockAccount(Row::string($first, 'account_id'));
            $row = $this->repository->fetchAll('SELECT ' . self::COLUMNS . ' FROM manual_credits WHERE id = :id FOR UPDATE', ['id' => $id])[0]
                ?? throw new ManualCreditRefused(ManualCreditRefused::NOT_FOUND);
            $received = \DateTimeImmutable::createFromFormat('!Y-m-d', Row::string($row, 'received_on'), new \DateTimeZone('Africa/Lagos'));
            if ($received === false) {
                throw new \RuntimeException('A manual credit has an unreadable date.');
            }
            $change = new ManualCreditChange(
                $id,
                Row::string($row, 'number'),
                Row::string($row, 'account_id'),
                new Money(Row::int($row, 'amount_minor'), Currency::from(Row::string($row, 'currency'))),
                $received,
            );
            $step($row, $change);

            return $change;
        });
    }

    /** @param array<string, mixed> $row */
    private static function stage(array $row, string $state): void
    {
        if (Row::string($row, 'state') !== $state) {
            throw new ManualCreditRefused(ManualCreditRefused::WRONG_STAGE);
        }
    }

    /** Exactly one row moved from the state the step read under its lock. */
    private static function changed(int $rows): void
    {
        if ($rows !== 1) {
            throw new ManualCreditRefused(ManualCreditRefused::WRONG_STAGE);
        }
    }

    private function lockAccount(string $accountId): void
    {
        if ($this->repository->fetchAll('SELECT id FROM accounts WHERE id = :id FOR UPDATE', ['id' => $accountId]) === []) {
            throw new ManualCreditRefused(ManualCreditRefused::NOT_FOUND);
        }
    }

    /** MC-1: naira credit only goes to an account billed in naira. */
    private function naira(string $accountId): void
    {
        $billing = $this->repository->fetchAll('SELECT billing_currency FROM account_billing_details WHERE account_id = :account', ['account' => $accountId])[0] ?? null;
        if ($billing === null || ($billing['billing_currency'] ?? null) !== Currency::NGN->value) {
            throw new ManualCreditRefused(ManualCreditRefused::NOT_NAIRA);
        }
    }

    private function nextNumber(int $year): int
    {
        $this->connection->execute(
            "INSERT INTO document_sequences (kind, year, seq_value) VALUES ('manual', :year, 1) ON DUPLICATE KEY UPDATE seq_value = seq_value + 1",
            ['year' => $year],
        );

        return Row::int($this->repository->fetchAll("SELECT seq_value FROM document_sequences WHERE kind = 'manual' AND year = :year FOR UPDATE", ['year' => $year])[0] ?? [], 'seq_value');
    }

    private static function duplicate(\RuntimeException $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_manual_credits_reference')) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        return $value === null ? null : (is_scalar($value) ? (string) $value : null);
    }

    /** @param array<string, mixed> $row */
    private static function iso(array $row, string $column): ?string
    {
        $value = self::text($row, $column);
        if ($value === null) {
            return null;
        }
        $at = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));

        return $at->format(\DATE_ATOM);
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
