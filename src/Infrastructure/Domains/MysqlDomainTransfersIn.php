<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Domains;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\TransferIn\DomainTransferInStore;
use PaxofiCloud\Application\Domains\TransferIn\TransferInView;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInLine;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInStore;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferredDomain;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Transfers in, in MySQL (THREAT-MODEL-PROVISIONING.md §4.32). The web tier
 * reads only names, states and times (it never selects the sealed code); the
 * provider worker reads the line with its sealed code, marks it sent, records
 * the domain and purges the code (PV-261, PV-262, PV-267).
 */
final readonly class MysqlDomainTransfersIn implements DomainTransferInStore, TransferInStore
{
    private const string OPEN = "('pending_payment', 'paid', 'fraud_review', 'fulfilling')";

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions)
    {
    }

    public function holder(string $name): ?string
    {
        $row = $this->repository->fetchAll('SELECT d.account_id FROM domains d WHERE d.name = :name
             AND NOT EXISTS (SELECT 1 FROM domain_transfers_out tx WHERE tx.domain_id = d.id AND tx.left_at IS NOT NULL)
             ORDER BY d.registered_at DESC LIMIT 1', ['name' => $name])[0] ?? null;

        return $row === null ? null : Row::string($row, 'account_id');
    }

    public function openTransfer(string $name): bool
    {
        return $this->repository->fetchAll(
            "SELECT 1 AS open FROM order_lines l JOIN orders o ON o.id = l.order_id
             WHERE l.domain = :name AND l.kind = 'domain_transfer_in' AND o.status IN " . self::OPEN . ' LIMIT 1',
            ['name' => $name],
        ) !== [];
    }

    public function transfers(string $accountId, \DateTimeImmutable $since, int $limit): array
    {
        $rows = $this->repository->fetchAll(
            "SELECT l.domain, o.id AS order_id, o.number, o.status, o.placed_at, t.sent_at, t.completed_at,
                    (SELECT j.state FROM provisioning_jobs j WHERE j.order_id = l.order_id AND j.line_no = l.line_no LIMIT 1) AS job_state
             FROM order_lines l
             JOIN orders o ON o.id = l.order_id
             JOIN domain_transfers_in t ON t.order_id = l.order_id AND t.line_no = l.line_no
             WHERE o.account_id = :account AND l.kind = 'domain_transfer_in' AND o.placed_at >= :since
             ORDER BY o.placed_at DESC, o.id
             LIMIT " . max(1, min(100, $limit)),
            ['account' => $accountId, 'since' => self::utc($since)],
        );
        $views = [];
        foreach ($rows as $row) {
            $sent = self::time($row, 'sent_at');
            $completed = self::time($row, 'completed_at');
            $job = $row['job_state'] ?? null;
            $views[] = new TransferInView(
                Row::string($row, 'domain'),
                Row::string($row, 'order_id'),
                Row::string($row, 'number'),
                TransferInView::stateOf(Row::string($row, 'status'), is_string($job) ? $job : null, $sent !== null, $completed !== null),
                self::time($row, 'placed_at') ?? new \DateTimeImmutable('@0'),
                $sent,
                $completed,
            );
        }

        return $views;
    }

    public function line(string $orderId, int $lineNo): ?TransferInLine
    {
        $row = $this->repository->fetchAll(
            "SELECT l.domain, l.years, l.price_minor, l.registrar, o.account_id, i.currency,
                    CASE WHEN p.order_id IS NOT NULL THEN 'private' ELSE l.whois_privacy END AS whois_privacy,
                    i.bill_to_name, i.bill_to_company, i.bill_to_line1, i.bill_to_line2, i.bill_to_city, i.bill_to_region,
                    i.bill_to_postcode, i.bill_to_country, i.bill_to_phone,
                    (SELECT idn.email FROM account_members m JOIN identities idn ON idn.id = m.identity_id
                     WHERE m.account_id = o.account_id AND m.role = 'owner' ORDER BY m.created_at, idn.id LIMIT 1) AS owner_email,
                    t.sealed_auth_code, t.sent_at,
                    (SELECT COUNT(*) FROM domains d WHERE d.order_id = l.order_id AND d.line_no = l.line_no) AS recorded
             FROM order_lines l
             LEFT JOIN order_line_privacy_changes p ON p.order_id = l.order_id AND p.line_no = l.line_no
             JOIN domain_transfers_in t ON t.order_id = l.order_id AND t.line_no = l.line_no
             JOIN orders o ON o.id = l.order_id
             JOIN invoices i ON i.order_id = l.order_id
             WHERE l.order_id = :order_id AND l.line_no = :line_no AND l.kind = 'domain_transfer_in'",
            ['order_id' => $orderId, 'line_no' => $lineNo],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        $currency = Currency::tryFrom(Row::string($row, 'currency'));
        if ($currency === null) {
            return null;
        }
        $sealed = $row['sealed_auth_code'] ?? null;

        return new TransferInLine(
            new RegistrationLine(
                $orderId,
                $lineNo,
                Row::string($row, 'account_id'),
                Row::string($row, 'domain'),
                Row::int($row, 'years'),
                Row::int($row, 'price_minor'),
                $currency,
                Row::string($row, 'registrar'),
                Row::string($row, 'bill_to_name'),
                self::nullable($row, 'bill_to_company'),
                Row::string($row, 'bill_to_line1'),
                self::nullable($row, 'bill_to_line2'),
                Row::string($row, 'bill_to_city'),
                Row::string($row, 'bill_to_region'),
                self::nullable($row, 'bill_to_postcode'),
                Row::string($row, 'bill_to_country'),
                Row::string($row, 'bill_to_phone'),
                self::nullable($row, 'owner_email'),
                WhoisPrivacy::ofStored(self::nullable($row, 'whois_privacy')),
            ),
            is_string($sealed) && $sealed !== '' ? $sealed : null,
            self::time($row, 'sent_at'),
            Row::int($row, 'recorded') > 0,
        );
    }

    public function markSent(string $orderId, int $lineNo, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'UPDATE domain_transfers_in SET sent_at = :at WHERE order_id = :order AND line_no = :line AND sent_at IS NULL',
            ['at' => self::utc($at), 'order' => $orderId, 'line' => $lineNo],
        );
    }

    public function record(TransferredDomain $domain): void
    {
        $this->transactions->transaction(function () use ($domain): void {
            // PV-267, PV-23: the unique order line makes a second record a no-op; a plain INSERT (no UPDATE on `domains`).
            $held = $this->repository->fetchAll(
                'SELECT 1 AS held FROM domains WHERE order_id = :order AND line_no = :line',
                ['order' => $domain->orderId, 'line' => $domain->lineNo],
            ) !== [];
            if (!$held) {
                $this->connection->execute(
                    'INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                     VALUES (:id, :account_id, :order_id, :line_no, :name, :registrar, NULL, :simulated, :registered, :expires)',
                    [
                        'id' => $domain->id,
                        'account_id' => $domain->accountId,
                        'order_id' => $domain->orderId,
                        'line_no' => $domain->lineNo,
                        'name' => $domain->name,
                        'registrar' => $domain->registrar,
                        'simulated' => $domain->simulated ? 1 : 0,
                        'registered' => self::utc($domain->transferredAt),
                        'expires' => self::utc($domain->expiresAt),
                    ],
                );
            }
            $at = self::utc($domain->transferredAt);
            $this->connection->execute(
                'UPDATE domain_transfers_in SET sent_at = COALESCE(sent_at, :sent), completed_at = COALESCE(completed_at, :at), sealed_auth_code = NULL, code_purged_at = COALESCE(code_purged_at, :purged)
                 WHERE order_id = :order AND line_no = :line',
                ['sent' => $at, 'at' => $at, 'purged' => $at, 'order' => $domain->orderId, 'line' => $domain->lineNo],
            );
        });
    }

    public function purgeCode(string $orderId, int $lineNo, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'UPDATE domain_transfers_in SET sealed_auth_code = NULL, code_purged_at = :at WHERE order_id = :order AND line_no = :line AND sealed_auth_code IS NOT NULL',
            ['at' => self::utc($at), 'order' => $orderId, 'line' => $lineNo],
        );
    }

    public function purgeAbandoned(\DateTimeImmutable $now, int $unsentDays): int
    {
        return $this->connection->execute(
            "UPDATE domain_transfers_in t JOIN orders o ON o.id = t.order_id
             SET t.sealed_auth_code = NULL, t.code_purged_at = :now
             WHERE t.sealed_auth_code IS NOT NULL
               AND (o.status IN ('expired', 'cancelled', 'failed', 'fulfilled', 'partially_fulfilled')
                    OR (t.sent_at IS NULL AND t.created_at < :cutoff))",
            ['now' => self::utc($now), 'cutoff' => self::utc($now->modify('-' . $unsentDays . ' days'))],
        );
    }

    /** @param array<string, mixed> $row */
    private static function nullable(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param array<string, mixed> $row */
    private static function time(array $row, string $column): ?\DateTimeImmutable
    {
        $value = $row[$column] ?? null;

        return is_string($value) && $value !== '' ? new \DateTimeImmutable($value, new \DateTimeZone('UTC')) : null;
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
