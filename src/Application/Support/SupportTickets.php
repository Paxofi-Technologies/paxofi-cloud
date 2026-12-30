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
use PaxofiCloud\Domain\Support\Department;
use PaxofiCloud\Domain\Support\Priority;
use PaxofiCloud\Domain\Support\TicketStatus;

/**
 * A customer's support tickets (THREAT-MODEL-SUPPORT.md). The caller has
 * checked the session and `support.view` or `support.manage`; the account
 * comes from that session (SU-1).
 */
final readonly class SupportTickets
{
    public const int OPENED_PER_HOUR = 10;
    public const int REPLIES_PER_HOUR = 30;
    public const int MAX_OPEN = 20;
    public const int MAX_MESSAGES = 200;
    private const int LISTED = 100;
    private const string ID = '/^[a-f0-9]{32}$/D';
    /** No letters or digits that look alike. */
    private const string ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function __construct(
        private SupportTicketStore $store,
        private SupportEmails $emails,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /** @return array{tickets: list<array<string, mixed>>, services: list<array{type: string, id: string, name: string}>} */
    public function list(string $accountId): array
    {
        return [
            'tickets' => array_map(static fn (SupportTicket $t): array => $t->toCustomer(), $this->store->ofAccount($accountId, self::LISTED)),
            'services' => $this->store->services($accountId),
        ];
    }

    /**
     * @return array{ticket: array<string, mixed>, messages: list<array{from: string, name: string, body: string, created_at: string}>}
     * @throws SupportRefused
     */
    public function detail(string $accountId, mixed $id): array
    {
        $ticket = $this->store->find($accountId, self::id($id)) ?? throw new SupportRefused(SupportRefused::NOT_FOUND);

        return [
            'ticket' => $ticket->toCustomer(),
            'messages' => array_map(static fn (array $m): array => [
                'from' => $m['from'],
                // SU-9: the customer is answered by us, not by a person they could look up.
                'name' => $m['from'] === 'staff' ? 'PaxofiCloud support' : $m['name'],
                'body' => $m['body'],
                'created_at' => SupportTicket::time($m['created_at']),
            ], $this->store->messages($ticket->id)),
        ];
    }

    /**
     * @param array<array-key, mixed> $input department, priority, subject, message, and service_type with service_id or neither
     * @return string the ticket's ID
     * @throws SupportRefused
     */
    public function open(string $identityId, string $accountId, ClientContext $client, array $input): string
    {
        $errors = [];
        $department = is_string($input['department'] ?? null) ? Department::tryFrom($input['department']) : null;
        $priority = is_string($input['priority'] ?? null) ? Priority::tryFrom($input['priority']) : null;
        if ($department === null) {
            $errors['department'] = SupportText::INVALID;
        }
        if ($priority === null) {
            $errors['priority'] = SupportText::INVALID;
        }
        [$subject, $problem] = SupportText::line($input['subject'] ?? null);
        if ($problem !== null) {
            $errors['subject'] = $problem;
        }
        [$message, $problem] = SupportText::message($input['message'] ?? null);
        if ($problem !== null) {
            $errors['message'] = $problem;
        }
        $service = null;
        if (($input['service_type'] ?? null) !== null || ($input['service_id'] ?? null) !== null) {
            $service = $this->service($accountId, $input['service_type'] ?? null, $input['service_id'] ?? null);
            if ($service === null) {
                $errors['service'] = SupportText::INVALID;
            }
        }
        if ($department === null || $priority === null || $subject === null || $message === null || $errors !== []) {
            throw new SupportRefused(SupportRefused::INVALID, $errors);
        }
        $this->limit('support-open:', $accountId, self::OPENED_PER_HOUR);

        $now = $this->clock->now();
        $ticket = new SupportTicket(bin2hex(random_bytes(16)), self::reference(), $accountId, $identityId, $department, $priority, $subject, $service, TicketStatus::Open, null, $now, $now, $priority->dueAt($now));
        $this->transactions->transaction(function () use ($ticket, $identityId, $message, $now): void {
            if ($this->store->lockAndCountOpen($ticket->accountId) >= self::MAX_OPEN) {
                throw new SupportRefused(SupportRefused::TOO_MANY_OPEN);
            }
            $this->store->add($ticket);
            $this->store->addMessage($ticket->id, $identityId, null, $message, $now);
            $this->emails->toCustomer($ticket, 'received');
            $this->emails->toStaff($ticket, 'opened');
        });
        $this->record(AuditEventType::SUPPORT_TICKET_OPENED, $client, $identityId, $ticket, ['department' => $department->value, 'priority' => $priority->value]);

        return $ticket->id;
    }

    /** @throws SupportRefused */
    public function reply(string $identityId, string $accountId, ClientContext $client, mixed $id, mixed $body): void
    {
        $id = self::id($id);
        [$message, $problem] = SupportText::message($body);
        if ($this->store->find($accountId, $id) === null) {
            throw new SupportRefused(SupportRefused::NOT_FOUND);
        }
        if ($message === null) {
            throw new SupportRefused(SupportRefused::INVALID, ['message' => $problem ?? SupportText::INVALID]);
        }
        $this->limit('support-reply:', $accountId, self::REPLIES_PER_HOUR);
        $ticket = $this->change($accountId, $id, function (SupportTicket $ticket, \DateTimeImmutable $now) use ($identityId, $message): SupportTicket {
            if ($this->store->countMessages($ticket->id) >= self::MAX_MESSAGES) {
                throw new SupportRefused(SupportRefused::FULL);
            }
            $this->store->addMessage($ticket->id, $identityId, null, $message, $now);
            $next = $ticket->customerWrote($now);
            // SU-11: one email for each time it starts to wait for us.
            if ($ticket->status !== TicketStatus::Open) {
                $this->emails->toStaff($next, 'replied');
            }

            return $next;
        });
        $this->record(AuditEventType::SUPPORT_TICKET_REPLIED, $client, $identityId, $ticket);
    }

    /** @throws SupportRefused */
    public function close(string $identityId, string $accountId, ClientContext $client, mixed $id): void
    {
        $ticket = $this->change($accountId, self::id($id), static fn (SupportTicket $ticket, \DateTimeImmutable $now): SupportTicket => $ticket->status === TicketStatus::Closed ? $ticket : $ticket->closed(SupportTicket::BY_CUSTOMER, $now));
        $this->record(AuditEventType::SUPPORT_TICKET_CLOSED, $client, $identityId, $ticket);
    }

    /** @param \Closure(SupportTicket, \DateTimeImmutable): SupportTicket $change */
    private function change(string $accountId, string $id, \Closure $change): SupportTicket
    {
        /** @var SupportTicket */
        return $this->transactions->transaction(function () use ($accountId, $id, $change): SupportTicket {
            $ticket = $this->store->lock($accountId, $id) ?? throw new SupportRefused(SupportRefused::NOT_FOUND);
            $next = $change($ticket, $this->clock->now());
            $this->store->save($next);

            return $next;
        });
    }

    /** @return array{type: string, id: string, name: string}|null */
    private function service(string $accountId, mixed $type, mixed $id): ?array
    {
        foreach ($this->store->services($accountId) as $service) {
            if ($service['type'] === $type && $service['id'] === $id) {
                return $service;
            }
        }

        return null;
    }

    private static function id(mixed $id): string
    {
        return is_string($id) && preg_match(self::ID, $id) === 1 ? $id : throw new SupportRefused(SupportRefused::NOT_FOUND);
    }

    private static function reference(): string
    {
        $reference = 'S-';
        for ($i = 0; $i < 8; ++$i) {
            $reference .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $reference;
    }

    private function limit(string $key, string $accountId, int $perHour): void
    {
        $retry = $this->limiter->hit($key . hash('sha256', $accountId), $perHour, 3600);
        if ($retry > 0) {
            throw new SupportRefused(SupportRefused::TOO_MANY, retryAfter: $retry);
        }
    }

    /** @param array<string, string> $details */
    private function record(string $type, ClientContext $client, string $identityId, SupportTicket $ticket, array $details = []): void
    {
        $this->audit->record($type, AuditEvent::SUCCESS, $client, $identityId, $ticket->accountId, ['ticket' => $ticket->id] + $details);
    }
}
