<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Application\Payments\Transfers\IssuedTransferAccount;
use PaxofiCloud\Application\Payments\Transfers\TransferPlacement;
use PaxofiCloud\Application\Payments\Transfers\TransferVerification;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Payments\MysqlBankTransferStore;
use PaxofiCloud\Infrastructure\Reconciliation\MysqlOurPayments;

/**
 * THREAT-MODEL-PAYMENTS.md §21 on MySQL: BT-1, BT-4 to BT-11, PT-102 to
 * PT-104, PT-108. Credit is read from the ledger, as everywhere else.
 */
final class BankTransferIntegrationTest extends CreditIntegrationTestCase
{
    private const string CODE = 'CUS_kpb3qj71u1m0rw8';
    private const string NUMBER = '9930000902';

    private MysqlBankTransferStore $transfers;
    private MysqlOurPayments $ours;

    protected function setUp(): void
    {
        parent::setUp();
        $container = AppFactory::create(self::basePath())->container();
        $connection = Resolve::get($container, Connection::class);
        $repository = Resolve::get($container, Repository::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        // One connection for the store and its ledger, as in the worker: the ledger posts inside the store's transaction.
        $this->transfers = new MysqlBankTransferStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions));
        $this->ours = new MysqlOurPayments($connection, $repository, $transactions, 'staging');
    }

    /** Alice asks, the worker claims and Paystack answers. */
    private function issue(): void
    {
        self::assertTrue($this->transfers->request(bin2hex(random_bytes(16)), self::ALICE, self::ALICE_ID, $this->now));
        $claimed = $this->transfers->claimRequested($this->now);
        self::assertNotNull($claimed);
        self::assertTrue($this->transfers->issued($claimed->id, new IssuedTransferAccount(self::CODE, '253', self::NUMBER, 'PAXOFICLOUD/ALICE TEST', 'Test Bank'), $this->now));
    }

    private function received(string $reference = 'T100'): string
    {
        self::assertTrue($this->transfers->recordTransfer(Gateway::Paystack, $reference, 'webhook', str_repeat('a', 64), $this->now));
        $due = $this->transfers->dueTransfers($this->now, 10);
        self::assertNotSame([], $due);

        return $due[0]->id;
    }

    private static function confirmed(string $reference = 'T100', int $amount = 2_500_000, string $tx = '4099260516', ?string $code = self::CODE, ?string $receiving = self::NUMBER, string $channel = 'dedicated_nuban', Currency $currency = Currency::NGN): TransferVerification
    {
        return new TransferVerification($reference, PaymentOutcome::Succeeded, new Money($amount, $currency), $tx, $channel, $code, $receiving, new Money(11_750, $currency), null);
    }

    /**
     * @param list<string> $params
     * @return list<mixed>
     */
    private static function row(string $sql, array $params): array
    {
        $statement = self::pdo()->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch(\PDO::FETCH_NUM);

        return is_array($row) ? $row : [];
    }

    public function testAskingForAnAccountIsOnceAndWhatTheWorkerGetsIsOnlyTheFourFields(): void
    {
        self::assertTrue($this->transfers->request(bin2hex(random_bytes(16)), self::ALICE, self::ALICE_ID, $this->now));
        self::assertFalse($this->transfers->request(bin2hex(random_bytes(16)), self::ALICE, self::ALICE_ID, $this->now));
        self::assertSame('requested', $this->transfers->account(self::ALICE)['state'] ?? null);

        $claimed = $this->transfers->claimRequested($this->now);
        self::assertNotNull($claimed);
        // A second worker gets nothing until the claim is five minutes old.
        self::assertNull($this->transfers->claimRequested($this->now->modify('+1 minute')));
        self::assertSame(['alice@example.test', 'Alice', 'Test', '+2348000000000'], [$claimed->request?->email, $claimed->request?->firstName, $claimed->request?->lastName, $claimed->request?->phone]);

        // A failure lets the customer ask again; an issued account is shown.
        self::assertTrue($this->transfers->failed($claimed->id, 'rejected', $this->now));
        self::assertSame('failed', $this->transfers->account(self::ALICE)['state'] ?? null);
        self::assertTrue($this->transfers->request(bin2hex(random_bytes(16)), self::ALICE, self::ALICE_ID, $this->now));
        $again = $this->transfers->claimRequested($this->now);
        self::assertNotNull($again);
        self::assertTrue($this->transfers->issued($again->id, new IssuedTransferAccount(self::CODE, '253', self::NUMBER, 'PAXOFICLOUD/ALICE TEST', 'Test Bank'), $this->now));
        self::assertSame(['state' => 'active', 'account_number' => self::NUMBER, 'account_name' => 'PAXOFICLOUD/ALICE TEST', 'bank_name' => 'Test Bank', 'failure_reason' => null], $this->transfers->account(self::ALICE));
    }

    public function testAMemberWithoutAConfirmedEmailCannotAsk(): void
    {
        self::pdo()->exec("UPDATE identities SET status = 'pending_verification', verified_at = NULL");
        try {
            $this->transfers->request(bin2hex(random_bytes(16)), self::ALICE, self::ALICE_ID, $this->now);
            self::fail('asked without a confirmed email');
        } catch (PaymentRefused $e) {
            self::assertSame(PaymentRefused::EMAIL_UNCONFIRMED, $e->reason);
        }
    }

    public function testAConfirmedTransferBecomesATopUpWithItsLedgerEntryOnce(): void
    {
        $this->issue();
        $id = $this->received();

        $placement = $this->transfers->place($id, self::confirmed(), $this->now);

        self::assertSame(TransferPlacement::CREDITED, $placement->outcome);
        self::assertSame(self::ALICE, $placement->accountId);
        self::assertFalse($placement->overLimit);
        $attempt = $placement->attemptId;
        self::assertIsString($attempt);
        self::assertSame(2_500_000, $this->credited());
        self::assertSame(['succeeded', '4099260516', 2500000, 11750, 0], self::row('SELECT state, gateway_transaction_id, paid_minor, fee_minor, surcharge_minor FROM payment_attempts WHERE id = ?', [$attempt]));
        self::assertSame(1, self::row('SELECT COUNT(*) FROM journal_entries WHERE source_key = ?', ['credit_topup:' . $attempt])[0]);
        self::assertSame(1, self::row('SELECT COUNT(*) FROM journal_entries WHERE source_key = ?', ['gateway_fee:' . $attempt])[0]);
        self::assertSame('credited', self::row('SELECT state FROM bank_transfer_receipts WHERE id = ?', [$id])[0]);

        // PT-102, PT-104: the same webhook again, or the same check again, adds nothing.
        self::assertFalse($this->transfers->recordTransfer(Gateway::Paystack, 'T100', 'webhook', str_repeat('b', 64), $this->now));
        self::assertSame(TransferPlacement::ALREADY, $this->transfers->place($id, self::confirmed(), $this->now)->outcome);
        self::assertSame(2_500_000, $this->credited());
        self::assertTrue($this->transfers->credited(Gateway::Paystack, '4099260516'));
    }

    public function testTheSameTransactionUnderAnotherReferenceIsNotCreditedTwice(): void
    {
        $this->issue();
        $this->transfers->place($this->received('T100'), self::confirmed('T100'), $this->now);
        $second = $this->received('T101');

        $placement = $this->transfers->place($second, self::confirmed('T101'), $this->now);

        self::assertSame([TransferPlacement::UNPLACED, 'duplicate'], [$placement->outcome, $placement->reason]);
        self::assertSame(2_500_000, $this->credited());
    }

    public function testATransferThatIsNotClearlyIntoThisAccountCreditsNothing(): void
    {
        $this->issue();
        $cases = [
            'not_transfer' => self::confirmed('T201', channel: 'card', tx: '201'),
            'currency' => self::confirmed('T202', tx: '202', currency: Currency::USD),
            'unknown_customer' => self::confirmed('T203', tx: '203', code: 'CUS_someoneelse01'),
            'other_account' => self::confirmed('T204', tx: '204', receiving: '9930000999'),
        ];
        foreach ($cases as $reason => $verification) {
            $placement = $this->transfers->place($this->received($verification->reference), $verification, $this->now);
            self::assertSame([TransferPlacement::UNPLACED, $reason], [$placement->outcome, $placement->reason], $reason);
        }
        self::assertSame(0, $this->credited());
        self::assertSame(0, self::row('SELECT COUNT(*) FROM journal_entries WHERE source_key LIKE ?', ['credit_topup:%'])[0]);
        self::assertSame(4, self::row('SELECT COUNT(*) FROM bank_transfer_receipts WHERE state = ?', ['unplaced'])[0]);
    }

    public function testMoneyAboveTheLimitsIsStillCreditedAndFlaggedAndAHoldStays(): void
    {
        $this->issue();
        $staff = str_repeat('e', 32);
        self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, 'bola@example.test', ?, 'Bola', 'active', NOW(6), ?)")
            ->execute([$staff, hash('sha256', 'bola@example.test'), random_bytes(32)]);
        self::pdo()->prepare("INSERT INTO credit_holds (id, account_id, held_by, note, held_at) VALUES (?, ?, ?, 'bank dispute', NOW(6))")
            ->execute([bin2hex(random_bytes(16)), self::ALICE, $staff]);

        $placement = $this->transfers->place($this->received(), self::confirmed(amount: 80_000_000), $this->now);

        self::assertSame(TransferPlacement::CREDITED, $placement->outcome);
        self::assertTrue($placement->overLimit);
        // TF-11: credited, but nothing can be spent while the hold is on.
        self::assertSame(0, $this->credited());
        self::assertSame(80_000_000, $this->credit->standing(self::ALICE, Currency::NGN)->balance);
    }

    public function testChecksAreCountedAndEndUnresolved(): void
    {
        $id = $this->received();
        self::assertTrue($this->transfers->rescheduled($id, 0, $this->now->modify('+1 minute'), $this->now));
        self::assertFalse($this->transfers->rescheduled($id, 0, $this->now->modify('+1 minute'), $this->now));
        self::assertSame([], $this->transfers->dueTransfers($this->now, 10));
        self::assertCount(1, $this->transfers->dueTransfers($this->now->modify('+1 minute'), 10));
        self::assertTrue($this->transfers->unresolved($id, 1, 'unanswered', $this->now));
        self::assertSame(['unresolved', 'unanswered'], self::row('SELECT state, reason FROM bank_transfer_receipts WHERE id = ?', [$id]));
    }

    public function testTheNightlyComparisonHandsOverATransferOnceAndKnowsItAfterwards(): void
    {
        $this->issue();
        // BT-11: a transfer whose webhook never came.
        self::assertFalse($this->ours->transfer(Gateway::Paystack, '4099260516', 'T100', $this->now));
        self::assertFalse($this->ours->transfer(Gateway::Paystack, '4099260516', 'T100', $this->now));
        self::assertSame(['reconciliation', 'pending'], self::row('SELECT source, state FROM bank_transfer_receipts WHERE gateway_reference = ?', ['T100']));

        $due = $this->transfers->dueTransfers($this->now, 10);
        $this->transfers->place($due[0]->id, self::confirmed(), $this->now);

        self::assertTrue($this->ours->transfer(Gateway::Paystack, '4099260516', 'T100', $this->now));
        self::assertFalse($this->ours->transfer(Gateway::Flutterwave, '4099260516', 'T100', $this->now));
    }
}
