<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\ManualCreditStore;
use PaxofiCloud\Application\Payments\ManualCredits\ManualCreditChange;
use PaxofiCloud\Application\Payments\ManualCredits\ManualCreditRefused;
use PaxofiCloud\Application\Payments\ManualCredits\NewManualCredit;

/** Manual credits in memory, with the same stage and second-person rules as MySQL; the money itself is tested on MySQL. */
final class InMemoryManualCreditStore implements ManualCreditStore
{
    /** @var array<string, array{credit: NewManualCredit, number: string, state: string, decided_by: ?string, reversal_by: ?string, reason: ?string}> */
    public array $rows = [];
    /** @var array<string, int> unspent credit per account, in kobo */
    public array $balances = [];
    /** @var list<string> accounts billed in naira */
    public array $naira = [];
    /** @var array{name: string, email: string}|null */
    public ?array $owner = ['name' => 'Ada Obi', 'email' => 'ada@example.test'];
    private int $next = 0;

    public function request(NewManualCredit $credit): ManualCreditChange
    {
        if (!in_array($credit->accountId, $this->naira, true)) {
            throw new ManualCreditRefused(ManualCreditRefused::NOT_NAIRA);
        }
        if (count(array_filter($this->rows, static fn (array $r): bool => $r['state'] === 'pending_approval')) >= self::MAX_WAITING) {
            throw new ManualCreditRefused(ManualCreditRefused::TOO_MANY_WAITING);
        }
        foreach ($this->rows as $row) {
            if ($row['credit']->bankReference === $credit->bankReference && !in_array($row['state'], ['rejected', 'cancelled'], true)) {
                throw new ManualCreditRefused(ManualCreditRefused::REFERENCE_USED);
            }
        }
        $number = sprintf('PXM-%s-%06d', $credit->requestedAt->format('Y'), ++$this->next);
        $this->rows[$credit->id] = ['credit' => $credit, 'number' => $number, 'state' => 'pending_approval', 'decided_by' => null, 'reversal_by' => null, 'reason' => null];

        return $this->change($credit->id);
    }

    public function approve(string $id, string $staffId, string $note, string $entryId, \DateTimeImmutable $now): ManualCreditChange
    {
        $row = $this->at($id, 'pending_approval');
        if ($row['credit']->requestedBy === $staffId) {
            throw new ManualCreditRefused(ManualCreditRefused::OWN_REQUEST);
        }
        $account = $row['credit']->accountId;
        $this->balances[$account] = ($this->balances[$account] ?? 0) + $row['credit']->amount->minorUnits;
        $this->put($id, 'credited', decidedBy: $staffId);

        return $this->change($id);
    }

    public function reject(string $id, string $staffId, string $note, \DateTimeImmutable $now): ManualCreditChange
    {
        $row = $this->at($id, 'pending_approval');
        if ($row['credit']->requestedBy === $staffId) {
            throw new ManualCreditRefused(ManualCreditRefused::OWN_REQUEST);
        }
        $this->put($id, 'rejected', decidedBy: $staffId);

        return $this->change($id);
    }

    public function cancel(string $id, string $staffId, \DateTimeImmutable $now): ManualCreditChange
    {
        $row = $this->at($id, 'pending_approval');
        if ($row['credit']->requestedBy !== $staffId) {
            throw new ManualCreditRefused(ManualCreditRefused::NOT_YOURS);
        }
        $this->put($id, 'cancelled', decidedBy: $staffId);

        return $this->change($id);
    }

    public function requestReversal(string $id, string $staffId, string $reason, string $note, \DateTimeImmutable $now): ManualCreditChange
    {
        $this->at($id, 'credited');
        $this->put($id, 'reversal_pending', reversalBy: $staffId, reason: $reason);

        return $this->change($id);
    }

    public function approveReversal(string $id, string $staffId, string $entryId, \DateTimeImmutable $now): ManualCreditChange
    {
        $row = $this->at($id, 'reversal_pending');
        if ($row['reversal_by'] === $staffId) {
            throw new ManualCreditRefused(ManualCreditRefused::OWN_REQUEST);
        }
        $account = $row['credit']->accountId;
        if (($this->balances[$account] ?? 0) < $row['credit']->amount->minorUnits) {
            throw new ManualCreditRefused(ManualCreditRefused::NOT_ENOUGH_CREDIT);
        }
        $this->balances[$account] -= $row['credit']->amount->minorUnits;
        $this->put($id, 'reversed', reversalBy: $row['reversal_by'], reason: $row['reason']);

        return $this->change($id);
    }

    public function dropReversal(string $id, string $staffId, bool $byAsker, \DateTimeImmutable $now): ManualCreditChange
    {
        $row = $this->at($id, 'reversal_pending');
        $asker = $row['reversal_by'] === $staffId;
        if ($byAsker !== $asker) {
            throw new ManualCreditRefused($byAsker ? ManualCreditRefused::NOT_YOURS : ManualCreditRefused::OWN_REQUEST);
        }
        $this->put($id, 'credited');

        return $this->change($id);
    }

    public function recent(int $limit): array
    {
        return array_values(array_map(static fn (array $r): array => [
            'id' => $r['credit']->id,
            'number' => $r['number'],
            'account_id' => $r['credit']->accountId,
            'account_name' => 'Ada Stores',
            'owner_name' => 'Ada',
            'owner_email' => 'ada@example.test',
            'amount_minor' => $r['credit']->amount->minorUnits,
            'currency' => $r['credit']->amount->currency->value,
            'received_on' => $r['credit']->receivedOn->format('Y-m-d'),
            'bank_reference' => $r['credit']->bankReference,
            'sender_name' => $r['credit']->senderName,
            'receiving_last4' => $r['credit']->receivingLast4,
            'note' => $r['credit']->note,
            'state' => $r['state'],
            'requested_by' => $r['credit']->requestedBy,
            'requested_by_name' => null,
            'requested_at' => $r['credit']->requestedAt->format(\DATE_ATOM),
            'decided_by_name' => null,
            'decided_at' => null,
            'decision_note' => null,
            'reversal_reason' => $r['reason'],
            'reversal_note' => null,
            'reversal_requested_by' => $r['reversal_by'],
            'reversal_requested_by_name' => null,
            'reversal_requested_at' => null,
            'reversal_decided_by_name' => null,
            'reversal_decided_at' => null,
        ], array_slice($this->rows, 0, $limit)));
    }

    public function owner(string $accountId): ?array
    {
        return $this->owner;
    }

    /** Keeps what was entered and who decided the credit; a new state replaces the rest. */
    private function put(string $id, string $state, ?string $decidedBy = null, ?string $reversalBy = null, ?string $reason = null): void
    {
        $row = $this->rows[$id];
        $this->rows[$id] = ['credit' => $row['credit'], 'number' => $row['number'], 'state' => $state, 'decided_by' => $decidedBy ?? $row['decided_by'], 'reversal_by' => $reversalBy, 'reason' => $reason];
    }

    /** @return array{credit: NewManualCredit, number: string, state: string, decided_by: ?string, reversal_by: ?string, reason: ?string} */
    private function at(string $id, string $state): array
    {
        $row = $this->rows[$id] ?? throw new ManualCreditRefused(ManualCreditRefused::NOT_FOUND);
        if ($row['state'] !== $state) {
            throw new ManualCreditRefused(ManualCreditRefused::WRONG_STAGE);
        }

        return $row;
    }

    private function change(string $id): ManualCreditChange
    {
        $row = $this->rows[$id];

        return new ManualCreditChange($id, $row['number'], $row['credit']->accountId, $row['credit']->amount, $row['credit']->receivedOn);
    }
}
