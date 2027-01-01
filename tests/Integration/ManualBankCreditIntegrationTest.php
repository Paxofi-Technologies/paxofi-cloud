<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Payments\ManualCredits\ManualCreditRefused;
use PaxofiCloud\Application\Payments\ManualCredits\NewManualCredit;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Ledger\LedgerAccount;
use PaxofiCloud\Domain\Ledger\Postings;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Payments\MysqlManualCreditStore;

/**
 * THREAT-MODEL-PAYMENTS.md §22 on MySQL: MC-2, MC-5 to MC-8, PT-112, PT-114,
 * PT-118, PT-119. Credit is read from the ledger, as everywhere else.
 */
final class ManualBankCreditIntegrationTest extends CreditIntegrationTestCase
{
    private const string BOLA = 'e1000000000000000000000000000001';
    private const string CHIKA = 'e1000000000000000000000000000002';
    private const string FEMI = 'e1000000000000000000000000000003';

    private MysqlManualCreditStore $store;
    private MysqlLedger $sameLedger;

    protected function setUp(): void
    {
        parent::setUp();
        $container = AppFactory::create(self::basePath())->container();
        $connection = Resolve::get($container, Connection::class);
        $repository = Resolve::get($container, Repository::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        // One connection for the store and its ledger: the ledger posts inside the store's transaction.
        $this->sameLedger = new MysqlLedger($connection, $repository, $transactions);
        $this->store = new MysqlManualCreditStore($connection, $repository, $transactions, $this->sameLedger);
        $pdo = self::pdo();
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role, created_at) VALUES (?, ?, 'owner', NOW(6))")->execute([self::ALICE, self::ALICE_ID]);
        foreach ([[self::BOLA, 'bola@example.test', 'Bola'], [self::CHIKA, 'chika@example.test', 'Chika'], [self::FEMI, 'femi@example.test', 'Femi']] as [$id, $email, $name]) {
            $pdo->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, ?, ?, ?, 'active', NOW(6), ?)")
                ->execute([$id, $email, hash('sha256', $email), $name, random_bytes(32)]);
        }
    }

    private function asked(string $reference = 'FT26364A1B', int $amount = 2_500_000, string $account = self::ALICE, string $by = self::FEMI): NewManualCredit
    {
        return new NewManualCredit(bin2hex(random_bytes(16)), $account, new Money($amount, Currency::NGN), new \DateTimeImmutable('2026-12-24'), $reference, 'ADA OBI STORES', '4821', 'Paid into GTBank.', $by, $this->now);
    }

    private function refused(\Closure $step): string
    {
        try {
            $step();
        } catch (ManualCreditRefused $e) {
            return $e->reason;
        }
        self::fail('The step was not refused.');
    }

    private function customerCredit(): int
    {
        return -$this->sameLedger->balance(LedgerAccount::CustomerCredit, Currency::NGN, self::ALICE);
    }

    public function testACreditIsPostedOnlyWhenASecondMemberApproves(): void
    {
        $asked = $this->asked();
        $change = $this->store->request($asked);
        self::assertSame('PXM-2026-000001', $change->number);
        self::assertSame(0, $this->customerCredit());

        self::assertSame(ManualCreditRefused::OWN_REQUEST, $this->refused(fn () => $this->store->approve($asked->id, self::FEMI, 'Mine.', bin2hex(random_bytes(16)), $this->now)));
        self::assertSame(ManualCreditRefused::NOT_YOURS, $this->refused(fn () => $this->store->cancel($asked->id, self::BOLA, $this->now)));
        $entry = bin2hex(random_bytes(16));
        $this->store->approve($asked->id, self::BOLA, 'Seen on the statement.', $entry, $this->now);

        self::assertSame(2_500_000, $this->customerCredit());
        self::assertSame(2_500_000, $this->sameLedger->balance(LedgerAccount::BankReceipts, Currency::NGN));
        self::assertSame(2_500_000, $this->credited());
        self::assertSame(['credited', $entry, 'manual_credit:' . $asked->id], self::row('SELECT m.state, m.entry_id, e.source_key FROM manual_credits m JOIN journal_entries e ON e.id = m.entry_id WHERE m.id = ?', [$asked->id]));
        // A second approval, of any stage that is not waiting, posts nothing more.
        self::assertSame(ManualCreditRefused::WRONG_STAGE, $this->refused(fn () => $this->store->approve($asked->id, self::CHIKA, 'Again.', bin2hex(random_bytes(16)), $this->now)));
        self::assertSame(ManualCreditRefused::WRONG_STAGE, $this->refused(fn () => $this->store->approveReversal($asked->id, self::CHIKA, bin2hex(random_bytes(16)), $this->now)));
        self::assertSame(2_500_000, $this->customerCredit());
        self::assertSame([], $this->sameLedger->verify()->problems);

        $list = $this->store->recent(10);
        self::assertSame(['Femi', 'Bola', 'Alice', 'alice@example.test'], [$list[0]['requested_by_name'], $list[0]['decided_by_name'], $list[0]['owner_name'], $list[0]['owner_email']]);
        self::assertSame(['name' => 'Alice', 'email' => 'alice@example.test'], $this->store->owner(self::ALICE));
    }

    /** MC-2, PT-112: the database itself refuses one member on both sides. */
    public function testTheDatabaseRefusesOneMemberForBothHalves(): void
    {
        $asked = $this->asked();
        $this->store->request($asked);
        $this->expectException(\PDOException::class);
        self::pdo()->prepare("UPDATE manual_credits SET state = 'rejected', decided_by = requested_by, decided_at = NOW(6) WHERE id = ?")->execute([$asked->id]);
    }

    /** MC-5, PT-114: one bank payment, one credit; a rejected request frees its reference. */
    public function testABankReferenceIsUsedOnce(): void
    {
        $first = $this->asked();
        $this->store->request($first);
        self::assertSame(ManualCreditRefused::REFERENCE_USED, $this->refused(fn () => $this->store->request($this->asked(account: self::BOB))));
        $this->store->reject($first->id, self::BOLA, 'Not on our statement.', $this->now);
        $second = $this->store->request($this->asked(account: self::BOB));
        self::assertSame('PXM-2026-000002', $second->number);
        self::assertSame(['rejected'], self::row('SELECT state FROM manual_credits WHERE id = ?', [$first->id]));
        self::assertSame([2], self::row('SELECT COUNT(*) FROM manual_credits WHERE bank_reference = ?', ['FT26364A1B']));
    }

    /** MC-1: naira credit only to an account billed in naira, checked again at approval. */
    public function testOnlyNairaAccounts(): void
    {
        $asked = $this->asked();
        $this->store->request($asked);
        self::pdo()->prepare("UPDATE account_billing_details SET billing_currency = 'USD' WHERE account_id = ?")->execute([self::ALICE]);
        self::assertSame(ManualCreditRefused::NOT_NAIRA, $this->refused(fn () => $this->store->approve($asked->id, self::BOLA, 'Seen.', bin2hex(random_bytes(16)), $this->now)));
        self::assertSame(ManualCreditRefused::NOT_NAIRA, $this->refused(fn () => $this->store->request($this->asked('FT000002'))));
        self::assertSame([0], self::row('SELECT COUNT(*) FROM journal_entries WHERE kind = ?', ['manual_credit']));
    }

    /** MC-12: at most ten wait at once. */
    public function testTheQueueHasACeiling(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->store->request($this->asked('REF' . (1000 + $i)));
        }
        self::assertSame(ManualCreditRefused::TOO_MANY_WAITING, $this->refused(fn () => $this->store->request($this->asked('REF9999'))));
    }

    /** MC-7, PT-118: two people, the whole amount, and only while it is unspent. */
    public function testTakingACreditBack(): void
    {
        $asked = $this->asked();
        $this->store->request($asked);
        $entry = bin2hex(random_bytes(16));
        $this->store->approve($asked->id, self::BOLA, 'Seen.', $entry, $this->now);

        $this->store->requestReversal($asked->id, self::CHIKA, 'bank_recalled', 'The bank recalled it.', $this->now);
        self::assertSame(ManualCreditRefused::OWN_REQUEST, $this->refused(fn () => $this->store->approveReversal($asked->id, self::CHIKA, bin2hex(random_bytes(16)), $this->now)));
        // Turned down: the credit stays and the request's columns are cleared.
        $this->store->dropReversal($asked->id, self::BOLA, false, $this->now);
        self::assertSame(['credited', null, null], self::row('SELECT state, reversal_reason, reversal_requested_by FROM manual_credits WHERE id = ?', [$asked->id]));

        // Spent in part, it cannot be taken back.
        $this->sameLedger->post(Postings::creditApplied(bin2hex(random_bytes(16)), bin2hex(random_bytes(16)), self::ALICE, new Money(1_000_000, Currency::NGN), $this->now));
        $this->store->requestReversal($asked->id, self::CHIKA, 'recorded_in_error', 'Wrong account.', $this->now);
        self::assertSame(ManualCreditRefused::NOT_ENOUGH_CREDIT, $this->refused(fn () => $this->store->approveReversal($asked->id, self::BOLA, bin2hex(random_bytes(16)), $this->now)));
        self::assertSame(['reversal_pending'], self::row('SELECT state FROM manual_credits WHERE id = ?', [$asked->id]));

        // With the money back, it can.
        $this->sameLedger->post(Postings::manualCredit(bin2hex(random_bytes(16)), bin2hex(random_bytes(16)), self::ALICE, new Money(1_000_000, Currency::NGN), $this->now));
        $reversal = bin2hex(random_bytes(16));
        $this->store->approveReversal($asked->id, self::BOLA, $reversal, $this->now);
        self::assertSame(['reversed', $reversal, 'reversal:' . $entry], self::row('SELECT m.state, m.reversal_entry_id, e.source_key FROM manual_credits m JOIN journal_entries e ON e.id = m.reversal_entry_id WHERE m.id = ?', [$asked->id]));
        self::assertSame(0, $this->customerCredit());
        self::assertSame(1_000_000, $this->sameLedger->balance(LedgerAccount::BankReceipts, Currency::NGN));
        self::assertSame([], $this->sameLedger->verify()->problems);
        // Reversed once only.
        self::assertSame(ManualCreditRefused::WRONG_STAGE, $this->refused(fn () => $this->store->requestReversal($asked->id, self::CHIKA, 'bank_recalled', 'Again.', $this->now)));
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
}
