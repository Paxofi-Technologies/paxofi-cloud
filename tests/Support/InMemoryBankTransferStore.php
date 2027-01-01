<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\BankTransferStore;
use PaxofiCloud\Application\Payments\Transfers\IssuedTransferAccount;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountToIssue;
use PaxofiCloud\Application\Payments\Transfers\TransferPlacement;
use PaxofiCloud\Application\Payments\Transfers\TransferToCheck;
use PaxofiCloud\Application\Payments\Transfers\TransferVerification;
use PaxofiCloud\Domain\Payments\Gateway;

/**
 * Transfer accounts and transfers in memory. What placing a transfer does
 * with money is tested on MySQL (BankTransferIntegrationTest); here the
 * placement is scripted, so the services' own rules can be tested.
 */
final class InMemoryBankTransferStore implements BankTransferStore
{
    /** @var array<string, array{state: 'requested'|'active'|'failed', account_number: ?string, account_name: ?string, bank_name: ?string, failure_reason: ?string}> by account */
    public array $accounts = [];
    /** @var list<TransferAccountToIssue> handed out by claimRequested(), first first */
    public array $toIssue = [];
    /** @var array<string, IssuedTransferAccount> by transfer account id */
    public array $issued = [];
    /** @var array<string, string> failure reason by transfer account id */
    public array $failures = [];
    /** @var list<string> transfer account ids tried again later */
    public array $later = [];
    /** @var list<TransferToCheck> */
    public array $due = [];
    public ?TransferPlacement $placement = null;
    /** @var list<string> transfers placed */
    public array $placed = [];
    /** @var array<string, string> next check by transfer id */
    public array $rescheduled = [];
    /** @var array<string, string> reason by transfer id */
    public array $unresolved = [];

    public function account(string $accountId): ?array
    {
        return $this->accounts[$accountId] ?? null;
    }

    public function request(string $id, string $accountId, string $identityId, \DateTimeImmutable $now): bool
    {
        $state = $this->accounts[$accountId]['state'] ?? null;
        if ($state !== null && $state !== 'failed') {
            return false;
        }
        $this->accounts[$accountId] = ['state' => 'requested', 'account_number' => null, 'account_name' => null, 'bank_name' => null, 'failure_reason' => null];

        return true;
    }

    public function claimRequested(\DateTimeImmutable $now): ?TransferAccountToIssue
    {
        return array_shift($this->toIssue);
    }

    public function issued(string $id, IssuedTransferAccount $account, \DateTimeImmutable $now): bool
    {
        $this->issued[$id] = $account;

        return true;
    }

    public function triedLater(string $id, \DateTimeImmutable $now): void
    {
        $this->later[] = $id;
    }

    public function failed(string $id, string $reason, \DateTimeImmutable $now): bool
    {
        $this->failures[$id] = $reason;

        return true;
    }

    public function recordTransfer(Gateway $gateway, string $reference, string $source, ?string $payloadSha256, \DateTimeImmutable $now): bool
    {
        return true;
    }

    public function dueTransfers(\DateTimeImmutable $now, int $limit): array
    {
        $due = array_slice($this->due, 0, $limit);
        $this->due = [];

        return $due;
    }

    public function place(string $transferId, TransferVerification $verification, \DateTimeImmutable $now): TransferPlacement
    {
        $this->placed[] = $transferId;

        return $this->placement ?? TransferPlacement::already();
    }

    public function rescheduled(string $transferId, int $checksSeen, \DateTimeImmutable $nextCheckAt, \DateTimeImmutable $now): bool
    {
        $this->rescheduled[$transferId] = $nextCheckAt->format(\DATE_ATOM);

        return true;
    }

    public function unresolved(string $transferId, int $checksSeen, string $reason, \DateTimeImmutable $now): bool
    {
        $this->unresolved[$transferId] = $reason;

        return true;
    }

    public function credited(Gateway $gateway, string $gatewayTransactionId): bool
    {
        return false;
    }
}
