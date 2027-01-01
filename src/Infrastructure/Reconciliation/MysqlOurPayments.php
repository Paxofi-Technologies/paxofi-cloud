<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Reconciliation;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Payments\PaymentVerifier;
use PaxofiCloud\Application\Payments\Transfers\TransferReference;
use PaxofiCloud\Application\Reconciliation\OurPayments;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Infrastructure\Payments\MysqlTransferReceipts;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Payment attempts for the nightly comparison (THREAT-MODEL-RECONCILIATION.md RC-3, RC-4). It never touches an amount, a state that is settled or the ledger. */
final readonly class MysqlOurPayments implements OurPayments
{
    private const string COLUMNS = 'id, reference, state, gateway_transaction_id, paid_minor, paid_currency, created_at';
    private const int AT_ONCE = 200;

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions, private string $environment)
    {
    }

    public function gateways(): array
    {
        $gateways = [];
        foreach ($this->repository->fetchAll('SELECT provider FROM payment_gateway_credentials WHERE environment = :environment ORDER BY provider', ['environment' => $this->environment]) as $row) {
            $gateway = Gateway::tryFrom(Row::string($row, 'provider'));
            if ($gateway !== null) {
                $gateways[] = $gateway;
            }
        }

        return $gateways;
    }

    public function byReference(Gateway $gateway, array $references): array
    {
        $found = [];
        foreach (array_chunk($references, self::AT_ONCE) as $some) {
            $names = [];
            foreach ($some as $i => $reference) {
                $names['r' . $i] = $reference;
            }
            foreach ($this->repository->fetchAll('SELECT ' . self::COLUMNS . ' FROM payment_attempts WHERE gateway = :gateway AND reference IN (:' . implode(', :', array_keys($names)) . ')', ['gateway' => $gateway->value] + $names) as $row) {
                $found[Row::string($row, 'reference')] = self::payment($row);
            }
        }

        return $found;
    }

    public function booked(Gateway $gateway, \DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        return array_map(self::payment(...), $this->repository->fetchAll(
            'SELECT ' . self::COLUMNS . " FROM payment_attempts WHERE state = 'succeeded' AND created_at >= :from AND gateway = :gateway AND state_changed_at < :until ORDER BY created_at, id",
            ['from' => self::utc($from), 'gateway' => $gateway->value, 'until' => self::utc($until)],
        ));
    }

    public function checkNow(string $attemptId, \DateTimeImmutable $now): bool
    {
        // The same two steps as after a webhook (PY-8, PY-12): only when the next check is, never what it finds.
        return (bool) $this->transactions->transaction(function () use ($attemptId, $now): bool {
            $at = self::utc($now);
            $row = $this->repository->fetchAll('SELECT state, checkout_url FROM payment_attempts WHERE id = :id FOR UPDATE', ['id' => $attemptId])[0] ?? null;
            if ($row === null || ($row['checkout_url'] ?? null) === null) {
                return false;
            }
            if (in_array($row['state'], ['pending', 'unknown'], true)) {
                $this->connection->execute('UPDATE payment_attempts SET next_check_at = :now WHERE id = :id AND (next_check_at IS NULL OR next_check_at > :now2)', ['now' => $at, 'now2' => $at, 'id' => $attemptId]);
            } elseif (in_array($row['state'], ['failed', 'abandoned'], true)) {
                $this->connection->execute(
                    "UPDATE payment_attempts SET state = 'unknown', checks = :last, next_check_at = :now, state_changed_at = :now2 WHERE id = :id",
                    ['last' => count(PaymentVerifier::SCHEDULE_SECONDS) - 1, 'now' => $at, 'now2' => $at, 'id' => $attemptId],
                );
            }

            return true;
        });
    }

    public function transfer(Gateway $gateway, string $gatewayTransactionId, string $reference, \DateTimeImmutable $now): bool
    {
        if ($gateway !== Gateway::Paystack) {
            return false;
        }
        if ($this->repository->fetchAll(
            "SELECT id FROM bank_transfer_receipts WHERE gateway = :gateway AND gateway_transaction_id = :tx AND state = 'credited'",
            ['gateway' => $gateway->value, 'tx' => $gatewayTransactionId],
        ) !== []) {
            return true;
        }
        // RC-1 holds: this only makes the ordinary transfer check due (BT-5); a second night adds nothing.
        if (TransferReference::valid($reference) !== null) {
            (new MysqlTransferReceipts($this->connection))->record($gateway, $reference, 'reconciliation', null, $now);
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, reference: string, state: string, transaction: ?string, paid_minor: ?int, paid_currency: ?string, created_at: \DateTimeImmutable}
     */
    private static function payment(array $row): array
    {
        return [
            'id' => Row::string($row, 'id'),
            'reference' => Row::string($row, 'reference'),
            'state' => Row::string($row, 'state'),
            'transaction' => ($row['gateway_transaction_id'] ?? null) === null ? null : Row::string($row, 'gateway_transaction_id'),
            'paid_minor' => ($row['paid_minor'] ?? null) === null ? null : Row::int($row, 'paid_minor'),
            'paid_currency' => ($row['paid_currency'] ?? null) === null ? null : Row::string($row, 'paid_currency'),
            'created_at' => new \DateTimeImmutable(Row::string($row, 'created_at'), new \DateTimeZone('UTC')),
        ];
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
