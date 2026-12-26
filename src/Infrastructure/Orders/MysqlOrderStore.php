<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Orders;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Infrastructure\Hosting\InvoiceDeadline;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Contracts\DuplicateIdempotencyKey;
use PaxofiCloud\Application\Contracts\Ledger;
use PaxofiCloud\Application\Contracts\OrderStore;
use PaxofiCloud\Domain\Ledger\Postings;
use PaxofiCloud\Domain\Orders\DocumentNumber;
use PaxofiCloud\Domain\Orders\InvoiceStatus;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * MySQL orders and invoices (migration 0024; commerce threat model CD-24,
 * CD-26). One transaction writes everything; numbers come from a row-locked
 * per-year sequence, so they are gap-free (INV-002), and the same
 * transaction locks the account's billing currency (CD-21) and posts the
 * invoice's issue entry to the ledger (PY-13), so an invoice never exists
 * without its receivable. Reads always filter by account in SQL.
 *
 * @phpstan-import-type OrderRow from OrderStore
 * @phpstan-import-type OrderLineRow from OrderStore
 * @phpstan-import-type InvoiceRow from OrderStore
 */
final readonly class MysqlOrderStore implements OrderStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    /** Newest orders an account can page through; older ones arrive with the billing history page (Sprint 3). */
    public const int LIST_CAP = 200;
    private const string SELECT = 'SELECT o.id, o.number, o.status, o.currency, o.subtotal_minor, o.tax_minor, o.total_minor, o.tax_name, o.tax_rate_bp, o.placed_at, ' . InvoiceDeadline::ORDER . ' AS expires_at,
            i.number AS invoice_number, i.status AS invoice_status
        FROM orders o JOIN invoices i ON i.order_id = o.id AND i.account_id = o.account_id';

    public function __construct(private Connection $connection, private Repository $repository, private TransactionManager $transactions, private Ledger $ledger)
    {
    }

    public function findByIdempotencyKey(string $accountId, string $key): ?array
    {
        $row = $this->repository->fetchAll(
            'SELECT id, request_hash FROM orders WHERE account_id = :account AND idempotency_key = :key',
            ['account' => $accountId, 'key' => $key],
        )[0] ?? null;

        return $row === null ? null : ['id' => Row::string($row, 'id'), 'request_hash' => Row::string($row, 'request_hash')];
    }

    public function place(NewOrder $order): array
    {
        try {
            /** @var array{order_number: string, invoice_number: string} */
            return $this->transactions->transaction(function () use ($order): array {
                $year = (int) $order->placedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y');
                $orderNumber = DocumentNumber::order($year, $this->next('order', $year));
                $invoiceNumber = DocumentNumber::invoice($year, $this->next('invoice', $year));
                $placed = self::utc($order->placedAt);
                $expires = self::utc($order->expiresAt);
                $subtotal = $order->subtotalMinor();
                $tax = $order->taxMinor();

                $this->connection->execute(
                    'INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                         billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
                     VALUES (:id, :number, :account, :identity, :status, :currency, :subtotal, :tax, :total, :tax_country, :tax_name, :tax_bp,
                         :billing_country, :visitor_country, :flagged, :terms, :key, :hash, :placed, :expires, :changed)',
                    [
                        'id' => $order->orderId,
                        'number' => $orderNumber,
                        'account' => $order->accountId,
                        'identity' => $order->identityId,
                        'status' => OrderStatus::PendingPayment->value,
                        'currency' => $order->currency->value,
                        'subtotal' => $subtotal,
                        'tax' => $tax,
                        'total' => $subtotal + $tax,
                        'tax_country' => $order->tax->country,
                        'tax_name' => $order->tax->name,
                        'tax_bp' => $order->tax->rate->value,
                        'billing_country' => $order->billTo->country,
                        'visitor_country' => $order->visitorCountry,
                        'flagged' => $order->flaggedForReview ? 1 : 0,
                        'terms' => $order->termsVersion,
                        'key' => $order->idempotencyKey,
                        'hash' => $order->requestHash,
                        'placed' => $placed,
                        'expires' => $expires,
                        'changed' => $placed,
                    ],
                );
                foreach ($order->lines as $i => $line) {
                    $this->connection->execute(
                        'INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id, whois_privacy, whois_public_consent_at, renews_domain_id)
                         VALUES (:order, :no, :kind, :domain, :years, :price, :tax, :total, :renew, :registrar, :cost, :cost_currency, :fx, :privacy, :consent, :renews)',
                        [
                            'order' => $order->orderId,
                            'no' => $i + 1,
                            'kind' => $line->kind(),
                            'renews' => $line->renewsDomainId,
                            'domain' => $line->domain,
                            'years' => $line->years(),
                            'price' => $line->priceMinor,
                            'tax' => $line->taxMinor,
                            'total' => $line->totalMinor(),
                            'renew' => $line->renewalPriceMinor,
                            'registrar' => $line->registrar,
                            'cost' => $line->costMinor,
                            'cost_currency' => $line->costCurrency,
                            'fx' => $line->fxSetId,
                            // PV-141: a renewal keeps the domain's privacy as it is.
                            'privacy' => $line->renewsDomainId === null && $line->hosting === null ? $line->privacy->value : null,
                            'consent' => $line->publicConsentAt === null ? null : self::utc($line->publicConsentAt),
                        ],
                    );
                    if ($line->hosting !== null) {
                        // HO-7: the plan and period as sold, in the same transaction.
                        $this->connection->execute(
                            'INSERT INTO order_line_hosting (order_id, line_no, plan_id, plan_name, package, cycle, months, domain_source)
                             VALUES (:order, :no, :plan, :name, :package, :cycle, :months, :source)',
                            [
                                'order' => $order->orderId,
                                'no' => $i + 1,
                                'plan' => $line->hosting->planId,
                                'name' => $line->hosting->planName,
                                'package' => $line->hosting->package,
                                'cycle' => $line->hosting->cycle->value,
                                'months' => $line->hosting->cycle->months(),
                                'source' => $line->hosting->source->value,
                            ],
                        );
                    }
                    if ($line->sealedAuthCode !== null) {
                        // PV-261: the sealed transfer code is stored with its line, in the same transaction.
                        $this->connection->execute(
                            'INSERT INTO domain_transfers_in (order_id, line_no, sealed_auth_code, created_at) VALUES (:order, :no, :sealed, :created)',
                            ['order' => $order->orderId, 'no' => $i + 1, 'sealed' => $line->sealedAuthCode, 'created' => $placed],
                        );
                    }
                }
                $b = $order->billTo;
                $this->connection->execute(
                    'INSERT INTO invoices (id, number, account_id, order_id, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                         bill_to_name, bill_to_company, bill_to_line1, bill_to_line2, bill_to_city, bill_to_region, bill_to_postcode, bill_to_country, bill_to_phone, bill_to_tin,
                         issued_at, due_at, expires_at, status_changed_at)
                     VALUES (:id, :number, :account, :order, :status, :currency, :subtotal, :tax, :total, :tax_country, :tax_name, :tax_bp,
                         :name, :company, :line1, :line2, :city, :region, :postcode, :country, :phone, :tin, :issued, :due, :expires, :changed)',
                    [
                        'id' => $order->invoiceId,
                        'number' => $invoiceNumber,
                        'account' => $order->accountId,
                        'order' => $order->orderId,
                        'status' => InvoiceStatus::Unpaid->value,
                        'currency' => $order->currency->value,
                        'subtotal' => $subtotal,
                        'tax' => $tax,
                        'total' => $subtotal + $tax,
                        'tax_country' => $order->tax->country,
                        'tax_name' => $order->tax->name,
                        'tax_bp' => $order->tax->rate->value,
                        'name' => $b->fullName,
                        'company' => $b->company,
                        'line1' => $b->addressLine1,
                        'line2' => $b->addressLine2,
                        'city' => $b->city,
                        'region' => $b->region,
                        'postcode' => $b->postcode,
                        'country' => $b->country,
                        'phone' => $b->phone,
                        'tin' => $b->tin,
                        'issued' => $placed,
                        // BR-10: new-order invoices are due immediately and expire after 72 hours; a renewal is due when the paid period ends.
                        'due' => $order->dueAt === null ? $placed : self::utc($order->dueAt),
                        'expires' => $expires,
                        'changed' => $placed,
                    ],
                );
                foreach ($order->lines as $i => $line) {
                    $this->connection->execute(
                        'INSERT INTO invoice_lines (invoice_id, line_no, description, amount_minor, tax_minor, total_minor) VALUES (:invoice, :no, :description, :amount, :tax, :total)',
                        [
                            'invoice' => $order->invoiceId,
                            'no' => $i + 1,
                            'description' => $line->description(),
                            'amount' => $line->priceMinor,
                            'tax' => $line->taxMinor,
                            'total' => $line->totalMinor(),
                        ],
                    );
                }
                $this->ledger->postInCurrentTransaction(Postings::invoiceIssued(
                    bin2hex(random_bytes(16)),
                    $order->invoiceId,
                    $order->accountId,
                    $order->currency,
                    $subtotal,
                    $tax,
                    $order->placedAt,
                ));
                // The first invoice fixes the billing currency (PRC-003).
                $this->connection->execute(
                    'UPDATE account_billing_details SET currency_locked_at = COALESCE(currency_locked_at, :at) WHERE account_id = :account',
                    ['at' => $placed, 'account' => $order->accountId],
                );

                return ['order_number' => $orderNumber, 'invoice_number' => $invoiceNumber];
            });
        } catch (\RuntimeException $e) {
            // PCF wraps the driver error; look for the unique-key violation on the idempotency index.
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_orders_idempotency')) {
                    throw new DuplicateIdempotencyKey('Idempotency key already used.', 0, $e);
                }
            }
            throw $e;
        }
    }

    public function find(string $accountId, string $orderId): ?array
    {
        return $this->rows($this->repository->fetchAll(
            self::SELECT . ' WHERE o.account_id = :account AND o.id = :id',
            ['account' => $accountId, 'id' => $orderId],
        ))[0] ?? null;
    }

    public function invoiceForOrder(string $accountId, string $orderId): ?array
    {
        $row = $this->repository->fetchAll(
            'SELECT i.id, i.number, i.status, i.currency, i.subtotal_minor, i.tax_minor, i.total_minor, i.tax_name, i.tax_rate_bp, i.tax_country,
                    i.bill_to_name, i.bill_to_company, i.bill_to_line1, i.bill_to_line2, i.bill_to_city, i.bill_to_region, i.bill_to_postcode,
                    i.bill_to_country, i.bill_to_phone, i.bill_to_tin, i.issued_at, i.due_at, ' . InvoiceDeadline::INVOICE . ' AS expires_at, o.id AS order_id, o.number AS order_number
             FROM invoices i JOIN orders o ON o.id = i.order_id AND o.account_id = i.account_id
             WHERE i.account_id = :account AND i.order_id = :order',
            ['account' => $accountId, 'order' => $orderId],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        $lines = [];
        foreach ($this->repository->fetchAll(
            'SELECT description, amount_minor, tax_minor, total_minor FROM invoice_lines WHERE invoice_id = :id ORDER BY line_no',
            ['id' => Row::string($row, 'id')],
        ) as $line) {
            $lines[] = [
                'description' => Row::string($line, 'description'),
                'amount' => Row::int($line, 'amount_minor'),
                'tax' => Row::int($line, 'tax_minor'),
                'total' => Row::int($line, 'total_minor'),
            ];
        }
        // INV-005 (PD-1): the invoice's credit notes, so the customer can download them.
        $creditNotes = [];
        foreach ($this->repository->fetchAll(
            'SELECT id, number, total_minor, issued_at FROM credit_notes WHERE invoice_id = :id AND account_id = :account ORDER BY issued_at, number LIMIT 100',
            ['id' => Row::string($row, 'id'), 'account' => $accountId],
        ) as $note) {
            $creditNotes[] = [
                'id' => Row::string($note, 'id'),
                'number' => Row::string($note, 'number'),
                'total' => Row::int($note, 'total_minor'),
                'issued_at' => self::atom(Row::string($note, 'issued_at')),
            ];
        }
        $optional = static fn (string $key): ?string => is_string($row[$key] ?? null) && $row[$key] !== '' ? $row[$key] : null;

        return [
            'number' => Row::string($row, 'number'),
            'status' => Row::string($row, 'status'),
            'currency' => Row::string($row, 'currency'),
            'subtotal' => Row::int($row, 'subtotal_minor'),
            'tax' => Row::int($row, 'tax_minor'),
            'total' => Row::int($row, 'total_minor'),
            'tax_name' => Row::string($row, 'tax_name'),
            'tax_rate_bp' => Row::int($row, 'tax_rate_bp'),
            'tax_country' => Row::string($row, 'tax_country'),
            'issued_at' => self::atom(Row::string($row, 'issued_at')),
            'due_at' => self::atom(Row::string($row, 'due_at')),
            'expires_at' => self::atom(Row::string($row, 'expires_at')),
            'order_id' => Row::string($row, 'order_id'),
            'order_number' => Row::string($row, 'order_number'),
            'bill_to' => [
                'name' => Row::string($row, 'bill_to_name'),
                'company' => $optional('bill_to_company'),
                'line1' => Row::string($row, 'bill_to_line1'),
                'line2' => $optional('bill_to_line2'),
                'city' => Row::string($row, 'bill_to_city'),
                'region' => Row::string($row, 'bill_to_region'),
                'postcode' => $optional('bill_to_postcode'),
                'country' => Row::string($row, 'bill_to_country'),
                'phone' => Row::string($row, 'bill_to_phone'),
                'tin' => $optional('bill_to_tin'),
            ],
            'lines' => $lines,
            'credit_notes' => $creditNotes,
        ];
    }

    public function forAccount(string $accountId, int $limit, int $offset): array
    {
        $rows = $this->repository->fetchAll(
            self::SELECT . ' WHERE o.account_id = :account ORDER BY o.placed_at DESC, o.number DESC LIMIT ' . self::LIST_CAP,
            ['account' => $accountId],
        );

        return $this->rows(array_slice($rows, max(0, $offset), max(1, min(50, $limit))));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<OrderRow>
     */
    private function rows(array $rows): array
    {
        $orders = [];
        foreach ($rows as $row) {
            $id = Row::string($row, 'id');
            $lines = $this->lines($id);
            $orders[] = [
                'id' => $id,
                'number' => Row::string($row, 'number'),
                'status' => Row::string($row, 'status'),
                'currency' => Row::string($row, 'currency'),
                'subtotal' => Row::int($row, 'subtotal_minor'),
                'tax' => Row::int($row, 'tax_minor'),
                'total' => Row::int($row, 'total_minor'),
                'tax_name' => Row::string($row, 'tax_name'),
                'tax_rate_bp' => Row::int($row, 'tax_rate_bp'),
                'placed_at' => self::atom(Row::string($row, 'placed_at')),
                'expires_at' => self::atom(Row::string($row, 'expires_at')),
                'invoice_number' => Row::string($row, 'invoice_number'),
                'invoice_status' => Row::string($row, 'invoice_status'),
                'lines' => $lines,
                'simulated' => in_array(true, array_column($lines, 'simulated'), true),
            ];
        }

        return $orders;
    }

    /** @return list<OrderLineRow> */
    private function lines(string $orderId): array
    {
        $lines = [];
        foreach ($this->repository->fetchAll(
            // PV-66: a line registered by the staging simulator says so; never set in production (PV-16).
            // PV-109: the WHOIS choice as registered: a staff switch to private wins, and no choice means private.
            'SELECT l.domain, l.kind, l.years, l.price_minor, l.tax_minor, l.total_minor, l.renewal_price_minor, COALESCE(d.simulated, 0) AS simulated,
                    CASE WHEN p.order_id IS NOT NULL THEN \'private\' ELSE l.whois_privacy END AS whois_privacy, h.plan_name, h.cycle
             FROM order_lines l LEFT JOIN domains d ON d.order_id = l.order_id AND d.line_no = l.line_no
             LEFT JOIN order_line_privacy_changes p ON p.order_id = l.order_id AND p.line_no = l.line_no
             LEFT JOIN order_line_hosting h ON h.order_id = l.order_id AND h.line_no = l.line_no
             WHERE l.order_id = :id ORDER BY l.line_no',
            ['id' => $orderId],
        ) as $row) {
            $lines[] = [
                'domain' => Row::string($row, 'domain'),
                'years' => Row::int($row, 'years'),
                'price' => Row::int($row, 'price_minor'),
                'tax' => Row::int($row, 'tax_minor'),
                'total' => Row::int($row, 'total_minor'),
                'renewal_price' => Row::int($row, 'renewal_price_minor'),
                'simulated' => Row::int($row, 'simulated') === 1,
                'whois_privacy' => WhoisPrivacy::ofStored(is_string($row['whois_privacy'] ?? null) ? $row['whois_privacy'] : null)->value,
                'hosting' => is_string($row['plan_name'] ?? null) ? ['plan' => $row['plan_name'], 'cycle' => Row::string($row, 'cycle'), 'change' => Row::string($row, 'kind') === 'hosting_change', 'renew' => Row::string($row, 'kind') === 'hosting_renew'] : null,
            ];
        }

        return $lines;
    }

    /** Next number for the kind and year; the upsert holds the row lock until the transaction ends. */
    private function next(string $kind, int $year): int
    {
        $this->connection->execute(
            'INSERT INTO document_sequences (kind, year, seq_value) VALUES (:kind, :year, 1) ON DUPLICATE KEY UPDATE seq_value = seq_value + 1',
            ['kind' => $kind, 'year' => $year],
        );

        return Row::int($this->repository->fetchAll('SELECT seq_value FROM document_sequences WHERE kind = :kind AND year = :year', ['kind' => $kind, 'year' => $year])[0] ?? [], 'seq_value');
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }

    private static function atom(string $mysqlUtc): string
    {
        return (new \DateTimeImmutable($mysqlUtc, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }
}
