<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\AccountCredit;
use PaxofiCloud\Application\Contracts\CreditStanding;
use PaxofiCloud\Application\Contracts\Ledger;
use PaxofiCloud\Application\Payments\CreditPayment;
use PaxofiCloud\Domain\Ledger\Postings;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Paying an invoice from account credit in MySQL (THREAT-MODEL-PAYMENTS.md
 * §16, AR-1 to AR-5). One transaction: the account row lock (AR-3), available
 * credit again under it (AR-2), the conditional invoice and order UPDATEs,
 * and the `credit_applied` entry, whose source key allows one per invoice.
 */
final readonly class MysqlAccountCredit implements AccountCredit
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
        private Ledger $ledger,
    ) {
    }

    public function available(string $accountId, Currency $currency): int
    {
        return (new CreditAvailability($this->repository))->available($accountId, $currency);
    }

    public function standing(string $accountId, Currency $currency): CreditStanding
    {
        return (new CreditAvailability($this->repository))->standing($accountId, $currency);
    }

    public function payOrder(string $accountId, string $orderId, \DateTimeImmutable $now): ?CreditPayment
    {
        /** @var CreditPayment|null */
        return $this->transactions->transaction(function () use ($accountId, $orderId, $now): ?CreditPayment {
            $credit = new CreditAvailability($this->repository);
            $credit->lock($accountId);
            $invoice = $this->repository->fetchAll(
                "SELECT i.id, i.number, i.currency, i.total_minor FROM invoices i JOIN orders o ON o.id = i.order_id
                 WHERE i.order_id = :order AND i.account_id = :account AND o.account_id = :order_account
                   AND i.status = 'unpaid' AND o.status = 'pending_payment'
                 FOR UPDATE",
                ['order' => $orderId, 'account' => $accountId, 'order_account' => $accountId],
            )[0] ?? null;
            if ($invoice === null) {
                return null;
            }
            // TF-9, PT-94: a payment is started under a lock on this invoice row, so none can appear after this look.
            if ($this->repository->fetchAll(
                "SELECT id FROM payment_attempts WHERE invoice_id = :invoice AND state IN ('initiated', 'pending', 'unknown') LIMIT 1",
                ['invoice' => Row::string($invoice, 'id')],
            ) !== []) {
                return null;
            }
            $total = new Money(Row::int($invoice, 'total_minor'), Currency::fromCode(Row::string($invoice, 'currency')));
            // AR-5: all or nothing; a zero total is never "paid from credit".
            if ($total->minorUnits <= 0 || $total->minorUnits > $credit->available($accountId, $total->currency)) {
                return null;
            }
            $invoiceId = Row::string($invoice, 'id');
            $at = $now->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
            if ($this->connection->execute(
                "UPDATE invoices SET status = 'paid', status_changed_at = :at WHERE id = :id AND status = 'unpaid'",
                ['at' => $at, 'id' => $invoiceId],
            ) !== 1) {
                return null;
            }
            if ($this->connection->execute(
                "UPDATE orders SET status = 'paid', status_changed_at = :at WHERE id = :id AND status = 'pending_payment'",
                ['at' => $at, 'id' => $orderId],
            ) !== 1) {
                throw new \RuntimeException('The order changed while its invoice was paid from credit.');
            }
            if (!$this->ledger->postInCurrentTransaction(Postings::creditApplied(bin2hex(random_bytes(16)), $invoiceId, $accountId, $total, $now))) {
                throw new \RuntimeException('The invoice was already paid from credit.');
            }

            return new CreditPayment($orderId, $invoiceId, Row::string($invoice, 'number'), $total);
        });
    }
}
