<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\ManualCredits\ManualCreditChange;
use PaxofiCloud\Application\Payments\ManualCredits\ManualCreditRefused;
use PaxofiCloud\Application\Payments\ManualCredits\NewManualCredit;

/**
 * Manual bank credits (THREAT-MODEL-PAYMENTS.md §22). Every step re-reads the
 * row under a lock and checks its state and who may take it, so two members
 * acting at once cannot both succeed. Nothing is ever deleted.
 *
 * @phpstan-type ManualCreditRow array{id: string, number: string, account_id: string, account_name: ?string, owner_name: ?string, owner_email: ?string, amount_minor: int, currency: string, received_on: string, bank_reference: string, sender_name: string, receiving_last4: string, note: string, state: string, requested_by: string, requested_by_name: ?string, requested_at: string, decided_by_name: ?string, decided_at: ?string, decision_note: ?string, reversal_reason: ?string, reversal_note: ?string, reversal_requested_by: ?string, reversal_requested_by_name: ?string, reversal_requested_at: ?string, reversal_decided_by_name: ?string, reversal_decided_at: ?string}
 */
interface ManualCreditStore
{
    /** MC-12: at most this many credits wait for approval at once. */
    public const int MAX_WAITING = 10;

    /**
     * MC-1, MC-4, MC-5, MC-12: naira billing, a free reference, room in the
     * queue; gives the request its `PXM-` number.
     *
     * @throws ManualCreditRefused
     */
    public function request(NewManualCredit $credit): ManualCreditChange;

    /**
     * MC-2, MC-6: by a member other than the one who asked; posts
     * `manual_credit:{id}` under the account's credit lock.
     *
     * @throws ManualCreditRefused
     */
    public function approve(string $id, string $staffId, string $note, string $entryId, \DateTimeImmutable $now): ManualCreditChange;

    /** @throws ManualCreditRefused */
    public function reject(string $id, string $staffId, string $note, \DateTimeImmutable $now): ManualCreditChange;

    /**
     * MC-8: only by the member who asked, while it waits.
     *
     * @throws ManualCreditRefused
     */
    public function cancel(string $id, string $staffId, \DateTimeImmutable $now): ManualCreditChange;

    /**
     * MC-7: asks to take a credited amount back.
     *
     * @throws ManualCreditRefused
     */
    public function requestReversal(string $id, string $staffId, string $reason, string $note, \DateTimeImmutable $now): ManualCreditChange;

    /**
     * MC-7: by a member other than the one who asked; the whole amount, only
     * if it is still unspent credit, under the account's credit lock.
     *
     * @throws ManualCreditRefused
     */
    public function approveReversal(string $id, string $staffId, string $entryId, \DateTimeImmutable $now): ManualCreditChange;

    /**
     * A reversal turned down by another member, or cancelled by the member
     * who asked for it; the credit stays added.
     *
     * @throws ManualCreditRefused
     */
    public function dropReversal(string $id, string $staffId, bool $byAsker, \DateTimeImmutable $now): ManualCreditChange;

    /**
     * Waiting stages first, then the newest.
     *
     * @return list<ManualCreditRow>
     */
    public function recent(int $limit): array;

    /** @return array{name: string, email: string}|null the account owner, for MC-10 */
    public function owner(string $accountId): ?array;
}
