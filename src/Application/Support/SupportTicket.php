<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Support;

use PaxofiCloud\Domain\Support\Department;
use PaxofiCloud\Domain\Support\Priority;
use PaxofiCloud\Domain\Support\TicketStatus;

/** One support ticket (THREAT-MODEL-SUPPORT.md), without its messages. */
final readonly class SupportTicket
{
    public const string BY_CUSTOMER = 'customer';
    public const string BY_STAFF = 'staff';

    /** @param array{type: string, id: string, name: string}|null $service */
    public function __construct(
        public string $id,
        public string $reference,
        public string $accountId,
        public string $openedBy,
        public Department $department,
        public Priority $priority,
        public string $subject,
        public ?array $service,
        public TicketStatus $status,
        public ?string $assignedTo,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $lastMessageAt,
        public \DateTimeImmutable $answerDueAt,
        public ?\DateTimeImmutable $firstAnsweredAt = null,
        public ?\DateTimeImmutable $alertedAt = null,
        public ?\DateTimeImmutable $closedAt = null,
        public ?string $closedBy = null,
    ) {
    }

    /** The customer wrote: it waits for us again, also when it was closed (SU-12). */
    public function customerWrote(\DateTimeImmutable $now): self
    {
        return $this->with(['status' => TicketStatus::Open, 'lastMessageAt' => $now, 'closedAt' => null, 'closedBy' => null]);
    }

    /** We wrote: the first one is the first answer, and whoever answers an unassigned ticket becomes responsible. */
    public function staffWrote(string $staffId, \DateTimeImmutable $now): self
    {
        return $this->with([
            'status' => TicketStatus::Answered,
            'lastMessageAt' => $now,
            'firstAnsweredAt' => $this->firstAnsweredAt ?? $now,
            'assignedTo' => $this->assignedTo ?? $staffId,
            'closedAt' => null,
            'closedBy' => null,
        ]);
    }

    /** @param self::BY_* $by */
    public function closed(string $by, \DateTimeImmutable $now): self
    {
        return $this->with(['status' => TicketStatus::Closed, 'closedAt' => $now, 'closedBy' => $by]);
    }

    public function sorted(Department $department, Priority $priority, ?string $assignedTo): self
    {
        return $this->with([
            'department' => $department,
            'priority' => $priority,
            'assignedTo' => $assignedTo,
            // SU-8: a new priority is a new target, and a new chance to be told about it.
            'answerDueAt' => $priority === $this->priority ? $this->answerDueAt : $priority->dueAt($this->createdAt),
            'alertedAt' => $priority === $this->priority ? $this->alertedAt : null,
        ]);
    }

    public function alerted(\DateTimeImmutable $now): self
    {
        return $this->with(['alertedAt' => $now]);
    }

    public function overdue(\DateTimeImmutable $now): bool
    {
        return $this->status === TicketStatus::Open && $this->firstAnsweredAt === null && $this->answerDueAt <= $now;
    }

    /** @return array<string, mixed> what the customer may see; never who is responsible or the target */
    public function toCustomer(): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'department' => $this->department->value,
            'priority' => $this->priority->value,
            'subject' => $this->subject,
            'service' => $this->service === null ? null : ['type' => $this->service['type'], 'name' => $this->service['name']],
            'status' => $this->status->value,
            'created_at' => self::time($this->createdAt),
            'last_message_at' => self::time($this->lastMessageAt),
        ];
    }

    /** @return array<string, mixed> */
    public function toStaff(\DateTimeImmutable $now): array
    {
        return [
            ...$this->toCustomer(),
            'account_id' => $this->accountId,
            'assigned_to' => $this->assignedTo,
            'answer_due_at' => self::time($this->answerDueAt),
            'first_answered_at' => $this->firstAnsweredAt === null ? null : self::time($this->firstAnsweredAt),
            'overdue' => $this->overdue($now),
            'closed_by' => $this->closedBy,
        ];
    }

    public static function time(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** @param array<string, mixed> $changes */
    private function with(array $changes): self
    {
        /** @phpstan-ignore argument.type (names and types of this class's own properties) */
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}
