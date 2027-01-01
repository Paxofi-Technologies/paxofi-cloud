<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Payments\Transfers\IssuedTransferAccount;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountToIssue;
use PaxofiCloud\Application\Payments\Transfers\TransferPlacement;
use PaxofiCloud\Application\Payments\Transfers\TransferToCheck;
use PaxofiCloud\Application\Payments\Transfers\TransferVerification;
use PaxofiCloud\Domain\Payments\Gateway;

/**
 * Bank transfer accounts and the transfers paid into them
 * (THREAT-MODEL-PAYMENTS.md §21). Every change is conditional on the row's
 * current state, so a second worker or a replay changes nothing.
 *
 * @phpstan-type TransferAccountRow array{state: 'requested'|'active'|'failed', account_number: ?string, account_name: ?string, bank_name: ?string, failure_reason: ?string}
 */
interface BankTransferStore
{
    public const int CLAIM_TIMEOUT_SECONDS = 300;

    /** @return TransferAccountRow|null the account's transfer account, if it ever asked for one */
    public function account(string $accountId): ?array;

    /**
     * BT-1: records the request, or asks again after a failure.
     *
     * @return bool false when the account already has one requested or active
     */
    public function request(string $id, string $accountId, string $identityId, \DateTimeImmutable $now): bool;

    /** The oldest requested account nobody is working on; one claimed more than CLAIM_TIMEOUT seconds ago is handed out again. */
    public function claimRequested(\DateTimeImmutable $now): ?TransferAccountToIssue;

    /** requested → active with what the gateway returned. False when it was no longer requested. */
    public function issued(string $id, IssuedTransferAccount $account, \DateTimeImmutable $now): bool;

    /** Counts a try and leaves it requested; it is claimed again after CLAIM_TIMEOUT seconds. */
    public function triedLater(string $id, \DateTimeImmutable $now): void;

    /** requested → failed with a fixed reason. */
    public function failed(string $id, string $reason, \DateTimeImmutable $now): bool;

    /**
     * BT-5, BT-11: a transfer to check, once per gateway reference.
     *
     * @param 'webhook'|'reconciliation' $source
     * @return bool false when the reference was already recorded
     */
    public function recordTransfer(Gateway $gateway, string $reference, string $source, ?string $payloadSha256, \DateTimeImmutable $now): bool;

    /**
     * Pending transfers whose check is due, oldest first, each claimed for
     * CLAIM_TIMEOUT seconds.
     *
     * @return list<TransferToCheck>
     */
    public function dueTransfers(\DateTimeImmutable $now, int $limit): array;

    /**
     * BT-6, BT-7, BT-9, one transaction: a transfer the gateway confirmed
     * becomes a top-up with a succeeded payment attempt and its ledger entry,
     * or is kept as unplaced with its reason. Only from pending.
     */
    public function place(string $transferId, TransferVerification $verification, \DateTimeImmutable $now): TransferPlacement;

    /** BT-10: counts a check and sets the next one. Conditional on the checks read. */
    public function rescheduled(string $transferId, int $checksSeen, \DateTimeImmutable $nextCheckAt, \DateTimeImmutable $now): bool;

    /** BT-10: pending → unresolved after the last check. */
    public function unresolved(string $transferId, int $checksSeen, string $reason, \DateTimeImmutable $now): bool;

    /** BT-11: the gateway transaction is a transfer we already credited. */
    public function credited(Gateway $gateway, string $gatewayTransactionId): bool;
}
