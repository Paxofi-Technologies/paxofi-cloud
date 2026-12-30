<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Support;

use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/** The emails about a ticket (THREAT-MODEL-SUPPORT.md SU-6, SU-7), queued in the transaction of the change. Never a word of the ticket. */
final readonly class SupportEmails
{
    public function __construct(private SupportTicketStore $store, private StaffDirectory $directory, private EmailOutbox $outbox)
    {
    }

    /** @param 'received'|'answered'|'closed' $event */
    public function toCustomer(SupportTicket $ticket, string $event): void
    {
        $opener = $this->store->opener($ticket);
        if ($opener !== null) {
            $this->outbox->enqueue(new EmailAddress($opener['email']), EmailTemplates::SUPPORT_TICKET, ['name' => $opener['full_name'], 'event' => $event, 'reference' => $ticket->reference]);
        }
    }

    /**
     * @param 'opened'|'replied'|'overdue' $event
     * @return int how many were told
     */
    public function toStaff(SupportTicket $ticket, string $event): int
    {
        $people = $this->team($ticket);
        if ($event === 'overdue' || $people === []) {
            $people = array_column([...$people, ...$this->directory->activeHoldersOf(self::rolesWith(Permission::StaffManage))], null, 'id');
        }
        foreach ($people as $member) {
            $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::SUPPORT_STAFF, [
                'name' => $member['full_name'],
                'event' => $event,
                'reference' => $ticket->reference,
                'department' => $ticket->department->value,
                'priority' => $ticket->priority->value,
            ]);
        }

        return count($people);
    }

    /** @return list<array{id: string, email: string, full_name: string}> the member responsible, while they may still answer; otherwise the team */
    private function team(SupportTicket $ticket): array
    {
        if ($ticket->assignedTo !== null) {
            foreach ($this->directory->activeHoldersOf(self::rolesWith(Permission::TicketReply)) as $member) {
                if ($member['id'] === $ticket->assignedTo) {
                    return [$member];
                }
            }
        }

        return $this->directory->activeHoldersOf($ticket->department->team());
    }

    /** @return list<StaffRole> */
    public static function rolesWith(Permission $permission): array
    {
        return array_values(array_filter(StaffRole::cases(), static fn (StaffRole $role): bool => in_array($permission, $role->permissions(), true)));
    }
}
