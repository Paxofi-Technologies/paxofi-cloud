<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Support;

use PaxofiCloud\Application\Support\SupportTicket;
use PaxofiCloud\Domain\Support\Department;
use PaxofiCloud\Domain\Support\Priority;
use PaxofiCloud\Domain\Support\TicketStatus;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** Reads a row of support_tickets (migration 0099). */
final class SupportRows
{
    public const string COLUMNS = 't.id, t.reference, t.account_id, t.opened_by, t.department, t.priority, t.subject, t.service_type, t.service_id, t.service_name, t.status, t.assigned_to,
        t.created_at, t.last_message_at, t.answer_due_at, t.first_answered_at, t.alerted_at, t.closed_at, t.closed_by';

    private function __construct()
    {
    }

    /** @param array<string, mixed> $row */
    public static function ticket(array $row): SupportTicket
    {
        return new SupportTicket(
            Row::string($row, 'id'),
            Row::string($row, 'reference'),
            Row::string($row, 'account_id'),
            Row::string($row, 'opened_by'),
            Department::from(Row::string($row, 'department')),
            Priority::from(Row::string($row, 'priority')),
            Row::string($row, 'subject'),
            ($row['service_type'] ?? null) === null ? null : ['type' => Row::string($row, 'service_type'), 'id' => Row::string($row, 'service_id'), 'name' => Row::string($row, 'service_name')],
            TicketStatus::from(Row::string($row, 'status')),
            self::text($row, 'assigned_to'),
            self::time(Row::string($row, 'created_at')),
            self::time(Row::string($row, 'last_message_at')),
            self::time(Row::string($row, 'answer_due_at')),
            self::maybe($row, 'first_answered_at'),
            self::maybe($row, 'alerted_at'),
            self::maybe($row, 'closed_at'),
            self::text($row, 'closed_by'),
        );
    }

    public static function time(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    public static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $column): ?string
    {
        return ($row[$column] ?? null) === null ? null : Row::string($row, $column);
    }

    /** @param array<string, mixed> $row */
    private static function maybe(array $row, string $column): ?\DateTimeImmutable
    {
        $value = self::text($row, $column);

        return $value === null ? null : self::time($value);
    }
}
