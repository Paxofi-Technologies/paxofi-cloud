<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Support;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Application\Support\StaffSupportTickets;
use PaxofiCloud\Application\Support\SupportEmails;
use PaxofiCloud\Application\Support\SupportRefused;
use PaxofiCloud\Application\Support\SupportTicket;
use PaxofiCloud\Application\Support\SupportWatch;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Domain\Support\Department;
use PaxofiCloud\Domain\Support\Priority;
use PaxofiCloud\Domain\Support\TicketStatus;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\InMemorySupportStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-SUPPORT.md, the staff side (SU-T8, SU-T9) and the mail worker's checks (SU-T11, SU-12). */
final class StaffSupportTicketsTest extends TestCase
{
    private const string TICKET = 'c1000000000000000000000000000001';
    private const string ADA = 'd1000000000000000000000000000001';
    private const string BOLA = 'b1000000000000000000000000000001';
    private const string CHIKA = 'b2000000000000000000000000000002';
    private const string CATALOGUE = 'b3000000000000000000000000000003';
    private const string MANAGER = 'b4000000000000000000000000000004';

    private InMemorySupportStore $store;
    private InMemoryStaffDirectory $directory;
    private RecordingOutbox $outbox;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private StaffSupportTickets $staff;
    private SupportWatch $watch;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-01-13T09:00:00Z'));
        $now = $this->clock->now();
        $this->store = new InMemorySupportStore();
        $this->store->people[self::ADA] = ['email' => 'ada@example.test', 'full_name' => 'Ada Obi'];
        $this->store->add(new SupportTicket(self::TICKET, 'S-ABCDEFGH', 'a1000000000000000000000000000001', self::ADA, Department::Technical, Priority::High, 'Site down', null, TicketStatus::Open, null, $now, $now, Priority::High->dueAt($now)));
        $this->store->addMessage(self::TICKET, self::ADA, null, 'It is down.', $now);
        $this->directory = new InMemoryStaffDirectory();
        foreach ([self::BOLA => StaffRole::Support, self::CHIKA => StaffRole::Billing, self::CATALOGUE => StaffRole::Catalogue, self::MANAGER => StaffRole::SecurityAdmin] as $id => $role) {
            $this->directory->add($id, 'active', $role);
            $this->directory->profiles[$id] = ['email' => $role->value . '@example.test', 'full_name' => ucfirst($role->value)];
        }
        $this->outbox = new RecordingOutbox();
        $this->audit = new InMemoryAuditLog();
        $trail = AuditFixtures::trail($this->audit);
        $emails = new SupportEmails($this->store, $this->directory, $this->outbox);
        $this->staff = new StaffSupportTickets($this->store, $this->store, $emails, $this->directory, new StaffAuthorizer($this->directory, $trail), new ImmediateTransactions(), new ScriptedRateLimiter(), $this->clock, $trail);
        $this->watch = new SupportWatch($this->store, $this->store, $emails, new ImmediateTransactions(), $this->clock, new RecordingLogger());
    }

    private function reason(\Closure $action): string
    {
        try {
            $action();
        } catch (SupportRefused $e) {
            return $e->reason;
        }

        return 'accepted';
    }

    public function testEveryMethodNeedsThePermission(): void
    {
        $client = AuditFixtures::client();
        $in = ['id' => self::TICKET, 'message' => 'x', 'department' => 'billing', 'priority' => 'low', 'title' => 'x', 'body' => 'x'];
        $denied = 0;
        foreach ([
            fn () => $this->staff->list(self::CATALOGUE, $client, []),
            fn () => $this->staff->detail(self::CATALOGUE, $client, self::TICKET),
            fn () => $this->staff->reply(self::CATALOGUE, $client, $in),
            fn () => $this->staff->note(self::CATALOGUE, $client, $in),
            fn () => $this->staff->sort(self::CATALOGUE, $client, $in),
            fn () => $this->staff->close(self::CATALOGUE, $client, self::TICKET),
            fn () => $this->staff->saveReply(self::CATALOGUE, $client, ['id' => null] + $in),
            fn () => $this->staff->removeReply(self::CATALOGUE, $client, self::TICKET),
        ] as $action) {
            try {
                $action();
            } catch (StaffPermissionDenied) {
                ++$denied;
            }
        }
        self::assertSame(8, $denied);
        self::assertCount(1, $this->store->messages);
        self::assertSame([], $this->store->notes);
        self::assertSame([], $this->store->replies);
    }

    public function testAnAnswerIsTheFirstAnswerAndTheMemberBecomesResponsible(): void
    {
        $this->staff->reply(self::BOLA, AuditFixtures::client(), ['id' => self::TICKET, 'message' => 'We are looking into it.', 'close' => false]);
        $ticket = $this->store->tickets[self::TICKET];
        self::assertSame([TicketStatus::Answered, self::BOLA], [$ticket->status, $ticket->assignedTo]);
        self::assertEquals($this->clock->now(), $ticket->firstAnsweredAt);

        $this->clock->advance('+60 seconds');
        $this->staff->reply(self::CHIKA, AuditFixtures::client(), ['id' => self::TICKET, 'message' => 'Solved.', 'close' => true]);
        $closed = $this->store->tickets[self::TICKET];
        self::assertSame([TicketStatus::Closed, self::BOLA, 'staff'], [$closed->status, $closed->assignedTo, $closed->closedBy]);
        self::assertEquals($ticket->firstAnsweredAt, $closed->firstAnsweredAt);
        // One email for each answer, none more for closing with it, and no word of the answer.
        self::assertSame(['answered', 'answered'], array_map(static fn (array $q): string => $q['parameters']['event'] ?? '', $this->outbox->queued));
        self::assertStringNotContainsString('Solved', json_encode($this->outbox->queued, JSON_THROW_ON_ERROR));
        self::assertSame([AuditEventType::SUPPORT_TICKET_ANSWERED, AuditEventType::SUPPORT_TICKET_ANSWERED], $this->audit->types());
        self::assertSame(['actor' => self::BOLA, 'ticket' => self::TICKET, 'closed' => false], $this->audit->events[0]->details);
    }

    public function testANoteChangesNothingAndTellsNobody(): void
    {
        $before = $this->store->tickets[self::TICKET];
        $this->staff->note(self::BOLA, AuditFixtures::client(), ['id' => self::TICKET, 'message' => 'Customer was rude.']);
        self::assertEquals($before, $this->store->tickets[self::TICKET]);
        self::assertCount(1, $this->store->messages);
        self::assertSame([], $this->outbox->queued);
        $seen = $this->staff->detail(self::BOLA, AuditFixtures::client(), self::TICKET);
        self::assertSame('Customer was rude.', array_column((array) $seen['notes'], 'body')[0] ?? null);
        self::assertStringNotContainsString('rude', json_encode($this->audit->events, JSON_THROW_ON_ERROR));
    }

    public function testSortingSetsANewTargetFromTheOpening(): void
    {
        $this->clock->advance('+3600 seconds');
        $sort = fn (mixed $to, string $priority = 'low') => $this->staff->sort(self::BOLA, AuditFixtures::client(), ['id' => self::TICKET, 'department' => 'billing', 'priority' => $priority, 'assigned_to' => $to]);
        self::assertSame('validation_failed', $this->reason(fn () => $sort(self::CATALOGUE)));
        self::assertSame('validation_failed', $this->reason(fn () => $sort(null, 'huge')));
        $sort(self::CHIKA);
        $ticket = $this->store->tickets[self::TICKET];
        self::assertSame([Department::Billing, Priority::Low, self::CHIKA], [$ticket->department, $ticket->priority, $ticket->assignedTo]);
        self::assertSame('2027-01-18T09:00:00Z', SupportTicket::time($ticket->answerDueAt));
    }

    public function testClosingTellsTheCustomerOnce(): void
    {
        $this->staff->close(self::BOLA, AuditFixtures::client(), self::TICKET);
        $this->staff->close(self::BOLA, AuditFixtures::client(), self::TICKET);
        self::assertSame(['closed'], array_map(static fn (array $q): string => $q['parameters']['event'] ?? '', $this->outbox->queued));
        self::assertSame('ticket_not_found', $this->reason(fn () => $this->staff->close(self::BOLA, AuditFixtures::client(), str_repeat('0', 32))));
    }

    public function testSavedReplies(): void
    {
        $client = AuditFixtures::client();
        $this->staff->saveReply(self::BOLA, $client, ['id' => null, 'title' => 'DNS delay', 'body' => 'It can take a day.']);
        $id = (string) array_key_first($this->store->replies);
        self::assertSame('title_taken', $this->reason(fn () => $this->staff->saveReply(self::BOLA, $client, ['id' => null, 'title' => 'DNS delay', 'body' => 'x'])));
        self::assertSame('saved_reply_not_found', $this->reason(fn () => $this->staff->saveReply(self::BOLA, $client, ['id' => str_repeat('0', 32), 'title' => 'Other', 'body' => 'x'])));
        self::assertSame('validation_failed', $this->reason(fn () => $this->staff->saveReply(self::BOLA, $client, ['id' => null, 'title' => str_repeat('x', 81), 'body' => 'x'])));
        $this->staff->saveReply(self::BOLA, $client, ['id' => $id, 'title' => 'DNS delay', 'body' => 'It can take two days.']);
        self::assertSame('It can take two days.', $this->store->replies[$id]['body'] ?? null);
        $this->staff->removeReply(self::BOLA, $client, $id);
        self::assertSame('saved_reply_not_found', $this->reason(fn () => $this->staff->removeReply(self::BOLA, $client, $id)));
    }

    public function testTheListFiltersAndRefusesUnknownFilters(): void
    {
        $list = fn (array $query): array => $this->staff->list(self::BOLA, AuditFixtures::client(), $query);
        self::assertSame(['open' => 1, 'unassigned' => 1, 'overdue' => 0], $list([])['counts']);
        self::assertCount(1, (array) $list(['department' => 'technical', 'assigned' => 'nobody', 'search' => 'S-ABCDEFGH'])['tickets']);
        self::assertSame([], $list(['assigned' => 'me'])['tickets']);
        self::assertSame([], $list(['status' => 'closed'])['tickets']);
        // Only those who may answer can be made responsible.
        self::assertSame([['id' => self::CHIKA, 'name' => 'Billing'], ['id' => self::BOLA, 'name' => 'Support']], $list([])['members']);
        foreach ([['status' => 'x'], ['department' => 'x'], ['assigned' => self::BOLA], ['page' => '0'], ['search' => str_repeat('x', 255)]] as $query) {
            self::assertSame('validation_failed', $this->reason(fn () => $list($query)));
        }
    }

    public function testTooManyWritesAreRefused(): void
    {
        for ($i = 0; $i < StaffSupportTickets::WRITES_PER_HOUR; ++$i) {
            $this->staff->note(self::BOLA, AuditFixtures::client(), ['id' => self::TICKET, 'message' => 'x']);
        }
        self::assertSame('too_many_requests', $this->reason(fn () => $this->staff->note(self::BOLA, AuditFixtures::client(), ['id' => self::TICKET, 'message' => 'x'])));
    }

    public function testAMissedTargetIsToldOnceToTheTeamAndTheManagers(): void
    {
        $this->clock->advance('+14399 seconds');
        self::assertSame(0, $this->watch->checkTargets());
        $this->clock->advance('+1 seconds');
        self::assertSame([1, 0], [$this->watch->checkTargets(), $this->watch->checkTargets()]);
        self::assertSame(['support@example.test', 'security_admin@example.test'], array_column($this->outbox->queued, 'to'));
        self::assertTrue($this->store->tickets[self::TICKET]->overdue($this->clock->now()));

        // An answered ticket has met its target for good.
        $this->store->save($this->store->tickets[self::TICKET]->staffWrote(self::BOLA, $this->clock->now())->customerWrote($this->clock->now()));
        self::assertFalse($this->store->tickets[self::TICKET]->overdue($this->clock->now()->modify('+9 days')));
    }

    public function testATicketIsDeletedThreeYearsAfterItClosed(): void
    {
        $deleted = [$this->watch->deleteOld()];
        $this->store->save($this->store->tickets[self::TICKET]->closed(SupportTicket::BY_CUSTOMER, $this->clock->now()));
        foreach (['+1095 days', '+2 days'] as $later) {
            $this->clock->advance($later);
            $deleted[] = $this->watch->deleteOld();
        }
        self::assertSame([0, 0, 1], $deleted);
    }
}
