<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Contacts;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\Contacts\CircuitBreakingContactChanger;
use PaxofiCloud\Application\Domains\Contacts\DomainContact;
use PaxofiCloud\Application\Domains\Contacts\DomainContactChanger;
use PaxofiCloud\Application\Domains\Contacts\DomainContactWorker;
use PaxofiCloud\Application\Domains\Contacts\NewContactChange;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainContactStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingCircuit;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedContactChanger;
use PHPUnit\Framework\TestCase;

/** The provider worker sends contact changes to the registrar (THREAT-MODEL-PROVISIONING.md PV-325, PV-327, PV-328). */
final class DomainContactWorkerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';

    private InMemoryDomainContactStore $store;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->store = new InMemoryDomainContactStore();
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com', 'domainnameapi', false);
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-21T09:00:00Z'));
    }

    private function queue(): string
    {
        return (string) $this->store->add(new NewContactChange(
            self::DOMAIN,
            self::ACCOUNT,
            DomainContact::fromInput(DomainContactTest::valid()),
            'd1000000000000000000000000000001',
            $this->clock->now(),
            ['domainnameapi:real'],
        ), 3, 86400)->changeId;
    }

    /** @param list<DomainContactChanger> $changers */
    private function worker(array $changers, ?RecordingLogger $logger = null): DomainContactWorker
    {
        return new DomainContactWorker($this->store, $this->clock, $changers, AuditFixtures::trail($this->audit), null, $logger);
    }

    public function testASuccessBecomesTheCurrentContact(): void
    {
        $id = $this->queue();
        $changer = new ScriptedContactChanger('domainnameapi', false, [JobOutcome::succeeded()]);

        self::assertSame(1, $this->worker([$changer])->runOnce());

        self::assertSame('example.com', $changer->calls[0][0]);
        self::assertSame(['Ada', 'Obi', 'ada@example.ng', '101001'], [$changer->calls[0][1]->firstName, $changer->calls[0][1]->lastName, $changer->calls[0][1]->email, $changer->calls[0][1]->postcode]);
        self::assertSame(JobState::Succeeded, $this->store->changes[$id]['state']);
        $state = $this->store->state(self::ACCOUNT, self::DOMAIN);
        self::assertNotNull($state);
        self::assertFalse($state->fromInvoice);
        self::assertSame('Lagos', $state->contact?->city);
        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::DOMAIN_CONTACT_CHANGE_SUCCEEDED, $event->type);
        self::assertSame(['change', 'domain', 'attempt'], array_keys($event->details), 'PV-327: never the contact');
    }

    public function testAContactThatDoesNotOpenGoesToStaffAndNothingIsSent(): void
    {
        $id = $this->queue();
        $this->store->unreadable = true;
        $changer = new ScriptedContactChanger('domainnameapi', false, []);
        $this->worker([$changer])->runOnce();
        self::assertSame([JobState::NeedsStaff, 'contact_unreadable'], [$this->store->changes[$id]['state'], $this->store->changes[$id]['code']], 'PV-391');
    }

    public function testARegistryRefusalFailsForTheCustomerAndKeepsTheOldContact(): void
    {
        $id = $this->queue();
        $this->worker([new ScriptedContactChanger('domainnameapi', false, [JobOutcome::failed('contacts_refused')])])->runOnce();

        self::assertSame(JobState::Failed, $this->store->changes[$id]['state']);
        self::assertSame('contacts_refused', $this->store->changes[$id]['code']);
        self::assertTrue($this->store->state(self::ACCOUNT, self::DOMAIN)?->fromInvoice);
        self::assertSame(AuditEventType::DOMAIN_CONTACT_CHANGE_FAILED, $this->audit->events[0]->type);
    }

    public function testRetriesWaitThenStaffDecide(): void
    {
        $id = $this->queue();
        $changer = new ScriptedContactChanger('domainnameapi', false, array_fill(0, 5, JobOutcome::retry('provider_error')));
        $worker = $this->worker([$changer]);

        foreach (DomainContactWorker::WAITS as $attempt => $wait) {
            $worker->runOnce();
            self::assertSame(JobState::RetryWait, $this->store->changes[$id]['state'], 'attempt ' . $attempt);
            self::assertSame(0, $worker->runOnce(), 'not due yet');
            $this->clock->advance('+' . $wait . ' seconds');
        }
        $worker->runOnce();

        self::assertSame(JobState::NeedsStaff, $this->store->changes[$id]['state']);
        self::assertCount(5, $changer->calls);
        self::assertSame(AuditEventType::DOMAIN_CONTACT_CHANGE_NEEDS_STAFF, $this->audit->events[0]->type);
    }

    public function testARealDomainNeverReachesTheSimulator(): void
    {
        $id = $this->queue();
        $simulator = new ScriptedContactChanger('domainnameapi', true, [JobOutcome::succeeded()]);
        $this->worker([$simulator])->runOnce();

        self::assertSame([], $simulator->calls);
        self::assertSame(JobState::NeedsStaff, $this->store->changes[$id]['state']);
        self::assertSame('registrar_unsupported', $this->store->changes[$id]['code']);
    }

    public function testAnExceptionIsRetriedAndNeitherTheContactNorTheMessageIsLogged(): void
    {
        $id = $this->queue();
        $logger = new RecordingLogger();
        $this->worker([new ScriptedContactChanger('domainnameapi', false, [new \RuntimeException('ada@example.ng refused')])], $logger)->runOnce();

        self::assertSame(JobState::RetryWait, $this->store->changes[$id]['state']);
        self::assertSame('handler_error', $this->store->changes[$id]['code']);
        $logged = (string) json_encode([$logger->records, $this->audit->events]);
        self::assertStringNotContainsString('ada@example.ng', $logged);
        self::assertStringNotContainsString('Marina', $logged);
    }

    public function testAnOpenBreakerSendsNothing(): void
    {
        $id = $this->queue();
        $circuit = new RecordingCircuit(['domainnameapi' => 120]);
        $inner = new ScriptedContactChanger('domainnameapi', false, [JobOutcome::succeeded()]);
        $this->worker([new CircuitBreakingContactChanger($inner, $circuit)])->runOnce();

        self::assertSame([], $inner->calls, 'PV-49');
        self::assertSame(JobState::RetryWait, $this->store->changes[$id]['state']);
        self::assertSame('circuit_open', $this->store->changes[$id]['code']);
    }
}
