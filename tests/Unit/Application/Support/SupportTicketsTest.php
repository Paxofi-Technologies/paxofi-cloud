<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Support;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Support\SupportEmails;
use PaxofiCloud\Application\Support\SupportRefused;
use PaxofiCloud\Application\Support\SupportTicket;
use PaxofiCloud\Application\Support\SupportTickets;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Domain\Support\TicketStatus;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\ImmediateTransactions;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\InMemorySupportStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-SUPPORT.md, the customer's side (SU-T1, SU-T4, SU-T6, SU-T7). */
final class SupportTicketsTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string OTHER = 'a2000000000000000000000000000002';
    private const string ADA = 'd1000000000000000000000000000001';
    private const string BOLA = 'b1000000000000000000000000000001';
    private const string CHIKA = 'b2000000000000000000000000000002';
    private const string DOMAIN = 'f1000000000000000000000000000001';

    private InMemorySupportStore $store;
    private InMemoryStaffDirectory $directory;
    private RecordingOutbox $outbox;
    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    private MutableClock $clock;
    private SupportTickets $tickets;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-01-13T09:00:00Z'));
        $this->store = new InMemorySupportStore();
        $this->store->people[self::ADA] = ['email' => 'ada@example.test', 'full_name' => 'Ada Obi'];
        $this->store->services[self::ACCOUNT] = [['type' => 'domain', 'id' => self::DOMAIN, 'name' => 'shop.com']];
        $this->directory = new InMemoryStaffDirectory();
        $this->directory->add(self::BOLA, 'active', StaffRole::Support);
        $this->directory->add(self::CHIKA, 'active', StaffRole::Billing);
        $this->directory->profiles = [self::BOLA => ['email' => 'bola@example.test', 'full_name' => 'Bola'], self::CHIKA => ['email' => 'chika@example.test', 'full_name' => 'Chika']];
        $this->outbox = new RecordingOutbox();
        $this->audit = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
        $this->tickets = new SupportTickets($this->store, new SupportEmails($this->store, $this->directory, $this->outbox), new ImmediateTransactions(), $this->limiter, $this->clock, AuditFixtures::trail($this->audit));
    }

    /** @param array<string, mixed> $input */
    private function open(array $input = [], string $account = self::ACCOUNT): string
    {
        return $this->tickets->open(self::ADA, $account, AuditFixtures::client(), $input + ['department' => 'billing', 'priority' => 'normal', 'subject' => 'Wrong amount', 'message' => 'I was charged twice.']);
    }

    private function refused(\Closure $action): SupportRefused
    {
        try {
            $action();
        } catch (SupportRefused $e) {
            return $e;
        }
        self::fail('It was accepted.');
    }

    public function testOpeningTellsTheCustomerAndTheDepartment(): void
    {
        $id = $this->open(['service_type' => 'domain', 'service_id' => self::DOMAIN]);

        $ticket = $this->store->tickets[$id];
        self::assertMatchesRegularExpression('/^S-[2-9A-Z]{8}$/D', $ticket->reference);
        self::assertSame(TicketStatus::Open, $ticket->status);
        self::assertSame('2027-01-14T13:00:00Z', SupportTicket::time($ticket->answerDueAt));
        self::assertSame([['ada@example.test', 'support-ticket', 'received'], ['bola@example.test', 'support-staff', 'opened'], ['chika@example.test', 'support-staff', 'opened']], $this->sent());
        // SU-6: nothing the customer wrote is in an email.
        self::assertStringNotContainsString('charged', json_encode($this->outbox->queued, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('Wrong amount', json_encode($this->outbox->queued, JSON_THROW_ON_ERROR));
        self::assertSame([AuditEventType::SUPPORT_TICKET_OPENED], $this->audit->types());

        $seen = $this->tickets->detail(self::ACCOUNT, $id);
        self::assertSame(['type' => 'domain', 'name' => 'shop.com'], $seen['ticket']['service']);
        self::assertSame('I was charged twice.', $seen['messages'][0]['body']);
        self::assertSame([], array_intersect(['assigned_to', 'answer_due_at', 'overdue', 'account_id', 'notes'], array_keys($seen + $seen['ticket'])));
    }

    public function testWrongFieldsAreAllNamedAndNothingIsKept(): void
    {
        $e = $this->refused(fn () => $this->open(['department' => 'boss', 'priority' => null, 'subject' => '', 'message' => str_repeat('x', 5001), 'service_type' => 'domain', 'service_id' => 'f2000000000000000000000000000002']));
        self::assertSame(422, $e->status());
        self::assertSame(['department' => 'invalid', 'priority' => 'invalid', 'subject' => 'required', 'message' => 'too_long', 'service' => 'invalid'], $e->errors);
        self::assertSame([], $this->store->tickets);
        self::assertSame([], $this->limiter->hits);
        self::assertSame([], $this->outbox->queued);
    }

    public function testAnotherAccountsTicketIsLikeAnUnknownOne(): void
    {
        $id = $this->open();
        foreach ([$id, str_repeat('0', 32), 'x', null] as $wanted) {
            foreach ([
                fn () => $this->tickets->detail(self::OTHER, $wanted),
                fn () => $this->tickets->reply(self::ADA, self::OTHER, AuditFixtures::client(), $wanted, 'Hello'),
                fn () => $this->tickets->reply(self::ADA, self::OTHER, AuditFixtures::client(), $wanted, ''),
                fn () => $this->tickets->close(self::ADA, self::OTHER, AuditFixtures::client(), $wanted),
            ] as $action) {
                self::assertSame('ticket_not_found', $this->refused($action)->reason);
            }
        }
        self::assertSame([], $this->tickets->list(self::OTHER)['tickets']);
        self::assertSame([], $this->tickets->list(self::OTHER)['services']);
        self::assertCount(1, $this->store->messages);
    }

    public function testStaffHearOnceUntilTheyAnswerAndAClosedTicketOpensAgain(): void
    {
        $id = $this->open();
        $this->outbox->queued = [];
        $this->tickets->reply(self::ADA, self::ACCOUNT, AuditFixtures::client(), $id, 'One more thing');
        self::assertSame([], $this->sent());

        // Bola answered: from now on only Bola hears about it.
        $this->store->save($this->store->tickets[$id]->staffWrote(self::BOLA, $this->clock->now()));
        $this->tickets->reply(self::ADA, self::ACCOUNT, AuditFixtures::client(), $id, 'Thank you');
        self::assertSame([['bola@example.test', 'support-staff', 'replied']], $this->sent());

        $this->tickets->close(self::ADA, self::ACCOUNT, AuditFixtures::client(), $id);
        self::assertSame(TicketStatus::Closed, $this->store->tickets[$id]->status);
        self::assertSame('customer', $this->store->tickets[$id]->closedBy);
        $this->tickets->reply(self::ADA, self::ACCOUNT, AuditFixtures::client(), $id, 'It is back');
        self::assertSame(TicketStatus::Open, $this->store->tickets[$id]->status);
        self::assertNull($this->store->tickets[$id]->closedAt);
        self::assertCount(2, $this->outbox->queued);

        // Bola left: the department hears about it again.
        $this->directory->members[self::BOLA] = 'disabled';
        $this->store->save($this->store->tickets[$id]->staffWrote(self::BOLA, $this->clock->now()));
        $this->outbox->queued = [];
        $this->tickets->reply(self::ADA, self::ACCOUNT, AuditFixtures::client(), $id, 'Hello?');
        self::assertSame(['chika@example.test'], array_column($this->outbox->queued, 'to'));
    }

    public function testWithNobodyInTheDepartmentStaffManagersHear(): void
    {
        $this->directory->grants = [];
        $this->directory->add(self::CHIKA, 'active', StaffRole::SecurityAdmin);
        $this->open(['department' => 'sales']);
        self::assertSame(['ada@example.test', 'chika@example.test'], array_column($this->outbox->queued, 'to'));
    }

    public function testNobodyIsEmailedWhoLeftTheAccount(): void
    {
        $this->store->people = [];
        $this->open();
        self::assertSame(['support-staff'], array_values(array_unique(array_column($this->outbox->queued, 'template'))));
    }

    public function testTheLimits(): void
    {
        $id = $this->open();
        for ($i = 1; $i < SupportTickets::OPENED_PER_HOUR; ++$i) {
            $this->open();
        }
        $e = $this->refused(fn () => $this->open());
        self::assertSame([429, 3600], [$e->status(), $e->retryAfter]);
        $this->limiter->hits = [];
        for ($i = SupportTickets::OPENED_PER_HOUR; $i < SupportTickets::MAX_OPEN; ++$i) {
            $this->open();
        }
        $this->limiter->hits = [];
        self::assertSame('too_many_open_tickets', $this->refused(fn () => $this->open())->reason);
        self::assertCount(SupportTickets::MAX_OPEN, $this->store->tickets);

        for ($i = 0; $i < SupportTickets::REPLIES_PER_HOUR; ++$i) {
            $this->tickets->reply(self::ADA, self::ACCOUNT, AuditFixtures::client(), $id, 'More');
        }
        self::assertSame(429, $this->refused(fn () => $this->tickets->reply(self::ADA, self::ACCOUNT, AuditFixtures::client(), $id, 'More'))->status());
        for ($i = 0; $i < SupportTickets::MAX_MESSAGES; ++$i) {
            $this->store->addMessage($id, self::ADA, null, 'Old', $this->clock->now());
        }
        $this->limiter->hits = [];
        self::assertSame('ticket_full', $this->refused(fn () => $this->tickets->reply(self::ADA, self::ACCOUNT, AuditFixtures::client(), $id, 'More'))->reason);
    }

    /** @return list<array{string, string, string}> */
    private function sent(): array
    {
        return array_map(static fn (array $q): array => [$q['to'], $q['template'], $q['parameters']['event'] ?? ''], $this->outbox->queued);
    }
}
