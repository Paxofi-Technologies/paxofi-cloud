<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Support;

use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Support\Department;
use PaxofiCloud\Domain\Support\Priority;
use PaxofiCloud\Domain\Support\TicketStatus;

/** The staff side of support tickets (THREAT-MODEL-SUPPORT.md SU-7 to SU-11). Every method checks `ticket.reply` again. */
final readonly class StaffSupportTickets
{
    public const int WRITES_PER_HOUR = 120;
    public const int PER_PAGE = 25;
    private const int TITLE_MAX = 80;
    private const string ID = '/^[a-f0-9]{32}$/D';

    public function __construct(
        private SupportTicketStore $tickets,
        private StaffSupportStore $store,
        private SupportEmails $emails,
        private StaffDirectory $directory,
        private StaffAuthorizer $authorizer,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param array<array-key, mixed> $query status, department, assigned (me or nobody), search, page
     * @return array<string, mixed>
     * @throws SupportRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function list(string $staffId, ClientContext $client, array $query): array
    {
        $this->authorizer->authorize($staffId, Permission::TicketReply, $client);
        $status = TicketStatus::tryFrom(self::text($query, 'status') ?? TicketStatus::Open->value);
        $wanted = self::text($query, 'department');
        $department = $wanted === null ? null : Department::tryFrom($wanted);
        $page = self::text($query, 'page') ?? '1';
        $search = self::text($query, 'search');
        if ($status === null || ($wanted !== null && $department === null) || preg_match('/^[1-9][0-9]{0,3}$/D', $page) !== 1 || strlen($search ?? '') > 254) {
            throw new SupportRefused(SupportRefused::INVALID);
        }
        $assigned = match (self::text($query, 'assigned')) {
            null => null,
            'me' => $staffId,
            'nobody' => '',
            default => throw new SupportRefused(SupportRefused::INVALID),
        };
        $now = $this->clock->now();
        $rows = $this->store->search($status, $department, $assigned, $search, self::PER_PAGE + 1, ((int) $page - 1) * self::PER_PAGE);

        return [
            'tickets' => array_map(static fn (array $row): array => $row['ticket']->toStaff($now) + ['customer' => $row['customer']], array_slice($rows, 0, self::PER_PAGE)),
            'more' => count($rows) > self::PER_PAGE,
            'counts' => $this->store->counts($now),
            'members' => $this->members(),
            'saved_replies' => $this->store->savedReplies(),
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws SupportRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function detail(string $staffId, ClientContext $client, mixed $id, bool $opened = true): array
    {
        $this->authorizer->authorize($staffId, Permission::TicketReply, $client);
        $ticket = $this->tickets->find(null, self::id($id)) ?? throw new SupportRefused(SupportRefused::NOT_FOUND);
        if ($opened) {
            $this->record(AuditEventType::SUPPORT_TICKET_VIEWED, $client, $staffId, $ticket);
        }

        return [
            'ticket' => $ticket->toStaff($this->clock->now()),
            'customer' => $this->store->customer($ticket),
            'messages' => array_map(static fn (array $m): array => ['created_at' => SupportTicket::time($m['created_at'])] + $m, $this->tickets->messages($ticket->id)),
            'notes' => array_map(static fn (array $m): array => ['from' => 'note', 'created_at' => SupportTicket::time($m['created_at'])] + $m, $this->store->notes($ticket->id)),
        ];
    }

    /**
     * @param array<array-key, mixed> $input id, message, close
     * @throws SupportRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function reply(string $staffId, ClientContext $client, array $input): void
    {
        $message = $this->written($staffId, $client, $input);
        $close = ($input['close'] ?? false) === true;
        $ticket = $this->change($input['id'] ?? null, function (SupportTicket $ticket, \DateTimeImmutable $now) use ($staffId, $message, $close): SupportTicket {
            $this->tickets->addMessage($ticket->id, null, $staffId, $message, $now);
            $next = $ticket->staffWrote($staffId, $now);
            $this->emails->toCustomer($next, 'answered');

            return $close ? $next->closed(SupportTicket::BY_STAFF, $now) : $next;
        });
        $this->record(AuditEventType::SUPPORT_TICKET_ANSWERED, $client, $staffId, $ticket, ['closed' => $close]);
    }

    /**
     * SU-4: for staff only; the customer is told nothing.
     *
     * @param array<array-key, mixed> $input id, message
     * @throws SupportRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function note(string $staffId, ClientContext $client, array $input): void
    {
        $message = $this->written($staffId, $client, $input);
        $ticket = $this->change($input['id'] ?? null, function (SupportTicket $ticket, \DateTimeImmutable $now) use ($staffId, $message): SupportTicket {
            $this->store->addNote($ticket->id, $staffId, $message, $now);

            return $ticket;
        });
        $this->record(AuditEventType::SUPPORT_NOTE_ADDED, $client, $staffId, $ticket);
    }

    /**
     * @param array<array-key, mixed> $input id, department, priority, assigned_to
     * @throws SupportRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function sort(string $staffId, ClientContext $client, array $input): void
    {
        $this->allowed($staffId, $client);
        $department = is_string($input['department'] ?? null) ? Department::tryFrom($input['department']) : null;
        $priority = is_string($input['priority'] ?? null) ? Priority::tryFrom($input['priority']) : null;
        $assigned = $input['assigned_to'] ?? null;
        $errors = array_filter([
            'department' => $department === null ? SupportText::INVALID : null,
            'priority' => $priority === null ? SupportText::INVALID : null,
            'assigned_to' => $assigned !== null && !in_array($assigned, array_column($this->members(), 'id'), true) ? SupportText::INVALID : null,
        ]);
        if ($department === null || $priority === null || ($assigned !== null && !is_string($assigned)) || $errors !== []) {
            throw new SupportRefused(SupportRefused::INVALID, $errors);
        }
        $ticket = $this->change($input['id'] ?? null, static fn (SupportTicket $ticket): SupportTicket => $ticket->sorted($department, $priority, $assigned));
        $this->record(AuditEventType::SUPPORT_TICKET_SORTED, $client, $staffId, $ticket, ['department' => $department->value, 'priority' => $priority->value] + ($assigned === null ? [] : ['assigned_to' => $assigned]));
    }

    /** @throws SupportRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied */
    public function close(string $staffId, ClientContext $client, mixed $id): void
    {
        $this->allowed($staffId, $client);
        $ticket = $this->change($id, function (SupportTicket $ticket, \DateTimeImmutable $now): SupportTicket {
            if ($ticket->status === TicketStatus::Closed) {
                return $ticket;
            }
            $this->emails->toCustomer($ticket, 'closed');

            return $ticket->closed(SupportTicket::BY_STAFF, $now);
        });
        $this->record(AuditEventType::SUPPORT_TICKET_CLOSED, $client, $staffId, $ticket);
    }

    /**
     * @param array<array-key, mixed> $input id (null for a new one), title, body
     * @throws SupportRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function saveReply(string $staffId, ClientContext $client, array $input): void
    {
        $this->allowed($staffId, $client);
        [$title, $titleProblem] = SupportText::line($input['title'] ?? null, self::TITLE_MAX);
        [$body, $bodyProblem] = SupportText::message($input['body'] ?? null);
        if ($title === null || $body === null) {
            throw new SupportRefused(SupportRefused::INVALID, array_filter(['title' => $titleProblem, 'body' => $bodyProblem]));
        }
        $id = $input['id'] ?? null;
        if ($id !== null && !in_array($id, array_column($this->store->savedReplies(), 'id'), true)) {
            throw new SupportRefused(SupportRefused::REPLY_NOT_FOUND);
        }
        $id = is_string($id) ? $id : bin2hex(random_bytes(16));
        if (!$this->store->saveReply($id, $title, $body, $staffId, $this->clock->now())) {
            throw new SupportRefused(SupportRefused::TITLE_TAKEN);
        }
        $this->audit->record(AuditEventType::SUPPORT_SAVED_REPLY_CHANGED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'reply' => $id, 'removed' => false]);
    }

    /** @throws SupportRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied */
    public function removeReply(string $staffId, ClientContext $client, mixed $id): void
    {
        $this->allowed($staffId, $client);
        if (!is_string($id) || preg_match(self::ID, $id) !== 1 || !$this->store->removeReply($id)) {
            throw new SupportRefused(SupportRefused::REPLY_NOT_FOUND);
        }
        $this->audit->record(AuditEventType::SUPPORT_SAVED_REPLY_CHANGED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'reply' => $id, 'removed' => true]);
    }

    /** @return list<array{id: string, name: string}> who can be made responsible */
    private function members(): array
    {
        $members = array_map(static fn (array $m): array => ['id' => $m['id'], 'name' => $m['full_name']], $this->directory->activeHoldersOf(SupportEmails::rolesWith(Permission::TicketReply)));
        usort($members, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $members;
    }

    private function allowed(string $staffId, ClientContext $client): void
    {
        $this->authorizer->authorize($staffId, Permission::TicketReply, $client);
        $retry = $this->limiter->hit('staff:support:' . $staffId, self::WRITES_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new SupportRefused(SupportRefused::TOO_MANY, retryAfter: $retry);
        }
    }

    /** @param array<array-key, mixed> $input */
    private function written(string $staffId, ClientContext $client, array $input): string
    {
        $this->allowed($staffId, $client);
        [$message, $problem] = SupportText::message($input['message'] ?? null);

        return $message ?? throw new SupportRefused(SupportRefused::INVALID, ['message' => $problem ?? SupportText::INVALID]);
    }

    /** @param \Closure(SupportTicket, \DateTimeImmutable): SupportTicket $change */
    private function change(mixed $id, \Closure $change): SupportTicket
    {
        $id = self::id($id);

        /** @var SupportTicket */
        return $this->transactions->transaction(function () use ($id, $change): SupportTicket {
            $ticket = $this->tickets->lock(null, $id) ?? throw new SupportRefused(SupportRefused::NOT_FOUND);
            $next = $change($ticket, $this->clock->now());
            $this->tickets->save($next);

            return $next;
        });
    }

    private static function id(mixed $id): string
    {
        return is_string($id) && preg_match(self::ID, $id) === 1 ? $id : throw new SupportRefused(SupportRefused::NOT_FOUND);
    }

    /** @param array<array-key, mixed> $query */
    private static function text(array $query, string $key): ?string
    {
        $value = $query[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @param array<string, string|bool> $details */
    private function record(string $type, ClientContext $client, string $staffId, SupportTicket $ticket, array $details = []): void
    {
        $this->audit->record($type, AuditEvent::SUCCESS, $client, accountId: $ticket->accountId, details: ['actor' => $staffId, 'ticket' => $ticket->id] + $details);
    }
}
