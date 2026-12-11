<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Email;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\EmailDeliveryEventStore;
use PaxofiCloud\Application\Contracts\EmailDeliveryReport;
use PaxofiCloud\Application\Email\Delivery\DeliveryEvent;
use PaxofiCloud\Application\Email\Delivery\EmailDeliveryFilter;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Delivery reports in MySQL (email threat model E-15). A report is stored
 * only against a sent outbox row of the same provider whose recipient hash
 * matches (M-19); a row keeps at most MAX_EVENTS_PER_MESSAGE (M-22).
 */
final readonly class MysqlEmailDeliveryEvents implements EmailDeliveryEventStore, EmailDeliveryReport
{
    public const int MAX_EVENTS_PER_MESSAGE = 20;
    /** Largest page the staff view asks for, plus one to know whether there is more. */
    public const int MAX_PAGE = 101;
    private const string TIME = 'Y-m-d H:i:s.u';

    /** Outbox `provider` values each report source may describe (Brevo's API and relay are one account). */
    private const array FAMILIES = [
        'brevo' => ['brevo', 'brevo-smtp'],
        'postmark' => ['postmark'],
        'resend' => ['resend'],
    ];

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function record(DeliveryEvent $event, \DateTimeImmutable $now): bool
    {
        $family = self::FAMILIES[$event->provider];
        if ($event->outboxId === null && $event->providerMessageId === null) {
            return false;
        }
        // A NULL parameter never matches, so one fixed statement covers both ways of naming the row.
        $rows = $this->repository->fetchAll(
            "SELECT id, recipient_hash FROM email_outbox
             WHERE (id = :outbox_id OR provider_message_id = :message_id) AND status = 'sent' AND provider IN (:p0, :p1) LIMIT 2",
            ['outbox_id' => $event->outboxId, 'message_id' => $event->providerMessageId, 'p0' => $family[0], 'p1' => $family[1] ?? $family[0]],
        );
        $outboxId = null;
        foreach ($rows as $row) {
            if (in_array(Row::string($row, 'recipient_hash'), $event->recipientHashes, true)) {
                $outboxId = Row::string($row, 'id');
                break;
            }
        }
        if ($outboxId === null) {
            return false;
        }
        $count = $this->repository->fetchAll('SELECT COUNT(*) AS n FROM email_delivery_events WHERE outbox_id = :id', ['id' => $outboxId]);
        if (Row::int($count[0] ?? ['n' => 0], 'n') >= self::MAX_EVENTS_PER_MESSAGE) {
            return false;
        }

        try {
            $this->connection->execute(
                'INSERT INTO email_delivery_events (outbox_id, provider, outcome, reason, occurred_at, received_at, dedupe_key)
                 VALUES (:outbox_id, :provider, :outcome, :reason, :occurred_at, :received_at, :dedupe_key)',
                [
                    'outbox_id' => $outboxId,
                    'provider' => $event->provider,
                    'outcome' => $event->outcome->value,
                    'reason' => $event->reason?->value,
                    'occurred_at' => self::time($event->occurredAt),
                    'received_at' => self::time($now),
                    'dedupe_key' => $event->dedupeKey,
                ],
            );
        } catch (\RuntimeException $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_email_delivery_events_dedupe')) {
                    return false;
                }
            }
            throw $e;
        }

        return true;
    }

    public function page(EmailDeliveryFilter $filter, int $limit): array
    {
        // One fixed statement; a filter left out is a NULL parameter that matches everything (SEC-011).
        $rows = $this->repository->fetchAll(
            "SELECT o.id, o.template, o.status, o.provider, o.attempts, o.last_error, o.created_at, o.sent_at,
                    (SELECT COUNT(*) FROM email_delivery_events c WHERE c.outbox_id = o.id) AS reports,
                    l.outcome, l.reason, l.occurred_at
             FROM email_outbox o
             LEFT JOIN email_delivery_events l ON l.id = (SELECT x.id FROM email_delivery_events x WHERE x.outbox_id = o.id ORDER BY x.occurred_at DESC, x.id DESC LIMIT 1)
             WHERE (:recipient IS NULL OR o.recipient_hash = :recipient_match)
               AND (:status IS NULL OR o.status = :status_match)
               AND (:outcome IS NULL
                    OR (:outcome_none = 'none' AND NOT EXISTS (SELECT 1 FROM email_delivery_events n WHERE n.outbox_id = o.id))
                    OR l.outcome = :outcome_match)
               AND (:before IS NULL OR (o.created_at, o.id) < (SELECT b.created_at, b.id FROM email_outbox b WHERE b.id = :before_match))
             ORDER BY o.created_at DESC, o.id DESC LIMIT " . self::MAX_PAGE,
            [
                'recipient' => $filter->recipientHash, 'recipient_match' => $filter->recipientHash,
                'status' => $filter->status, 'status_match' => $filter->status,
                'outcome' => $filter->outcome, 'outcome_none' => $filter->outcome, 'outcome_match' => $filter->outcome,
                'before' => $filter->before, 'before_match' => $filter->before,
            ],
        );
        $rows = array_slice($rows, 0, max(1, $limit));

        return array_map(static fn (array $row): array => [
            'id' => Row::string($row, 'id'),
            'template' => Row::string($row, 'template'),
            'status' => Row::string($row, 'status'),
            'provider' => self::optional($row, 'provider'),
            'attempts' => Row::int($row, 'attempts'),
            'last_error' => self::optional($row, 'last_error'),
            'created_at' => self::iso(Row::string($row, 'created_at')),
            'sent_at' => self::isoOptional(self::optional($row, 'sent_at')),
            'reports' => Row::int($row, 'reports'),
            'outcome' => self::optional($row, 'outcome'),
            'reason' => self::optional($row, 'reason'),
            'outcome_at' => self::isoOptional(self::optional($row, 'occurred_at')),
        ], $rows);
    }

    public function events(string $outboxId): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT provider, outcome, reason, occurred_at, received_at FROM email_delivery_events
             WHERE outbox_id = :id ORDER BY occurred_at, id LIMIT ' . self::MAX_EVENTS_PER_MESSAGE,
            ['id' => $outboxId],
        );

        return array_map(static fn (array $row): array => [
            'provider' => Row::string($row, 'provider'),
            'outcome' => Row::string($row, 'outcome'),
            'reason' => self::optional($row, 'reason'),
            'occurred_at' => self::iso(Row::string($row, 'occurred_at')),
            'received_at' => self::iso(Row::string($row, 'received_at')),
        ], $rows);
    }

    /** @param array<string, mixed> $row */
    private static function optional(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return $value === null ? null : (is_scalar($value) ? (string) $value : null);
    }

    /** Stored UTC time as ISO 8601 for the staff screen. */
    private static function iso(string $stored): string
    {
        return (new \DateTimeImmutable($stored, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }

    private static function isoOptional(?string $stored): ?string
    {
        return $stored === null ? null : self::iso($stored);
    }

    private static function time(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }
}
