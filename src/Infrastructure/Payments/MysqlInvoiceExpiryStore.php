<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Payments;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\InvoiceExpiryStore;
use PaxofiCloud\Application\Contracts\Ledger;
use PaxofiCloud\Domain\Ledger\Postings;
use PaxofiCloud\Infrastructure\Hosting\InvoiceDeadline;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Invoice expiry in MySQL (PY-16). The invoice update is conditional on its
 * state and on there being no open attempt at that moment, so a payment that
 * starts or settles concurrently wins; the ledger reversal is keyed by the
 * issue entry, so an invoice is reversed at most once.
 */
final readonly class MysqlInvoiceExpiryStore implements InvoiceExpiryStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    private const string NO_OPEN_ATTEMPT = "NOT EXISTS (SELECT 1 FROM payment_attempts a WHERE a.invoice_id = i.id AND a.state IN ('initiated', 'pending', 'unknown'))";

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
        private Ledger $ledger,
    ) {
    }

    public function dueForExpiry(\DateTimeImmutable $now, int $limit): array
    {
        $due = [];
        foreach ($this->repository->fetchAll(
            "SELECT i.id, i.order_id, i.account_id FROM invoices i
             WHERE i.status = 'unpaid' AND " . InvoiceDeadline::INVOICE . ' <= :now AND ' . self::NO_OPEN_ATTEMPT . '
             ORDER BY i.expires_at, i.id LIMIT ' . max(1, min(100, $limit)),
            ['now' => self::utc($now)],
        ) as $row) {
            $due[] = ['invoice_id' => Row::string($row, 'id'), 'order_id' => Row::string($row, 'order_id'), 'account_id' => Row::string($row, 'account_id')];
        }

        return $due;
    }

    public function expire(string $invoiceId, \DateTimeImmutable $now): bool
    {
        $at = self::utc($now);

        return (bool) $this->transactions->transaction(function () use ($invoiceId, $now, $at): bool {
            $cancelled = $this->connection->execute(
                "UPDATE invoices i SET i.status = 'cancelled', i.status_changed_at = :at
                 WHERE i.id = :id AND i.status = 'unpaid' AND " . InvoiceDeadline::INVOICE . ' <= :now AND ' . self::NO_OPEN_ATTEMPT,
                ['at' => $at, 'now' => $at, 'id' => $invoiceId],
            ) === 1;
            if (!$cancelled) {
                return false;
            }
            $this->closeOrder($invoiceId, 'expired', $now);

            return true;
        });
    }

    public function cancel(string $accountId, string $orderId, \DateTimeImmutable $now, bool $keepRenewals = false): string
    {
        $at = self::utc($now);

        /** @var 'cancelled'|'not_found'|'not_cancellable'|'payment_in_progress' */
        return $this->transactions->transaction(function () use ($accountId, $orderId, $now, $at, $keepRenewals): string {
            $row = $this->repository->fetchAll(
                'SELECT i.id FROM invoices i WHERE i.order_id = :order AND i.account_id = :account',
                ['order' => $orderId, 'account' => $accountId],
            )[0] ?? null;
            if ($row === null) {
                return 'not_found';
            }
            if ($keepRenewals && $this->repository->fetchAll("SELECT 1 AS renewal FROM order_lines WHERE order_id = :order AND kind = 'hosting_renew' LIMIT 1", ['order' => $orderId]) !== []) {
                return 'not_cancellable';
            }
            $invoiceId = Row::string($row, 'id');
            $cancelled = $this->connection->execute(
                "UPDATE invoices i SET i.status = 'cancelled', i.status_changed_at = :at
                 WHERE i.id = :id AND i.account_id = :account AND i.status = 'unpaid' AND " . self::NO_OPEN_ATTEMPT,
                ['at' => $at, 'id' => $invoiceId, 'account' => $accountId],
            ) === 1;
            if (!$cancelled) {
                $state = $this->repository->fetchAll(
                    "SELECT i.status, (SELECT COUNT(*) FROM payment_attempts a WHERE a.invoice_id = i.id AND a.state IN ('initiated', 'pending', 'unknown')) AS open_attempts
                     FROM invoices i WHERE i.id = :id",
                    ['id' => $invoiceId],
                )[0] ?? [];

                return ($state['status'] ?? '') === 'unpaid' && Row::int($state, 'open_attempts') > 0 ? 'payment_in_progress' : 'not_cancellable';
            }
            $this->closeOrder($invoiceId, 'cancelled', $now);

            return 'cancelled';
        });
    }

    public function cancelContext(string $orderId): ?array
    {
        $row = $this->repository->fetchAll(
            "SELECT i.account_id, o.number AS order_number, i.number AS invoice_number, idn.email, idn.full_name FROM orders o
             JOIN invoices i ON i.order_id = o.id
             LEFT JOIN account_members m ON m.account_id = i.account_id AND m.role = 'owner'
             LEFT JOIN identities idn ON idn.id = m.identity_id AND idn.status = 'active'
             WHERE o.id = :order ORDER BY idn.id IS NULL, m.created_at LIMIT 1",
            ['order' => $orderId],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        $email = $row['email'] ?? null;
        $name = $row['full_name'] ?? null;

        return [
            'account_id' => Row::string($row, 'account_id'),
            'order_number' => Row::string($row, 'order_number'),
            'invoice_number' => Row::string($row, 'invoice_number'),
            'owner_email' => is_string($email) && $email !== '' ? $email : null,
            'owner_name' => is_string($name) ? $name : '',
        ];
    }

    /** Inside the caller's transaction: order pending_payment → expired or cancelled, then the issue entry is reversed (at most once). */
    private function closeOrder(string $invoiceId, string $status, \DateTimeImmutable $now): void
    {
        $this->connection->execute(
            'UPDATE orders o JOIN invoices i ON i.order_id = o.id SET o.status = :status, o.status_changed_at = :at
             WHERE i.id = :id AND o.status = \'pending_payment\'',
            ['status' => $status, 'at' => self::utc($now), 'id' => $invoiceId],
        );
        $issued = $this->ledger->entryForSource(Postings::invoiceIssuedKey($invoiceId));
        if ($issued !== null) {
            $this->ledger->postInCurrentTransaction($issued->reversal(bin2hex(random_bytes(16)), $now));
        }
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
