<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\HostingDomainProofReader;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Contracts\HostingServiceStore;
use PaxofiCloud\Application\Hosting\CircuitBreakingHostingAccounts;
use PaxofiCloud\Application\Hosting\FoundHostingAccount;
use PaxofiCloud\Application\Hosting\HostingCreateHandler;
use PaxofiCloud\Application\Hosting\HostingDomainProof;
use PaxofiCloud\Application\Hosting\HostingServiceLine;
use PaxofiCloud\Application\Hosting\HostingWriteGuard;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\HostingUserName;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryHostingDomains;
use PaxofiCloud\Tests\Support\InMemoryHostingServers;
use PaxofiCloud\Tests\Support\InMemoryHostingServices;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingCircuit;
use PaxofiCloud\Tests\Support\ScriptedHostingAccounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Creating a hosting account once (THREAT-MODEL-HOSTING.md HO-3, HO-6, HO-8 to HO-15; H-05, H-06, H-09, H-10). */
final class HostingCreateHandlerTest extends TestCase
{
    private const string ALICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ORDER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private InMemoryHostingServices $services;
    private InMemoryHostingServers $servers;
    private InMemoryHostingDomains $domains;
    private ScriptedHostingAccounts $accounts;
    private RecordingCircuit $circuit;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private bool $switch = true;
    private ?bool $shown = true;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-01-31T12:00:00Z'));
        $this->services = new InMemoryHostingServices();
        $this->servers = new InMemoryHostingServers();
        $this->domains = new InMemoryHostingDomains();
        $this->domains->owned = [self::ALICE => ['shop-test.com']];
        $this->accounts = new ScriptedHostingAccounts();
        $this->circuit = new RecordingCircuit();
        $this->audit = new InMemoryAuditLog();
        $this->server('1', 40);
        $this->server('2', 10);
        $this->line(DomainSource::Account);
    }

    /** @param list<string> $packages */
    private function server(string $digit, int $disk, array $packages = ['paxofi_starter'], ServerState $state = ServerState::Open, int $max = 200): void
    {
        $id = str_repeat($digit, 32);
        $this->servers->add(new HostingServer($id, 'Web ' . $digit, 'web' . $digit . '.hosting.test', $state, $max, 80), 'staff', $this->clock->now());
        $this->servers->recordReading($id, new ServerReading(0, $disk, $packages), $this->clock->now());
    }

    private function line(DomainSource $source, ?JobState $registration = null, ?string $email = 'alice@example.test'): void
    {
        $this->services->lines[self::ORDER . ':2'] = new HostingServiceLine(self::ALICE, 'shop-test.com', $source, str_repeat('c', 32), 'paxofi_starter', BillingCycle::Monthly, $email, $registration);
    }

    private function run_(bool $uncertain = false): JobOutcome
    {
        $switches = $this->createStub(SwitchReader::class);
        $switches->method('isOn')->willReturnCallback(fn (OperatingSwitch $s): bool => $s === OperatingSwitch::HostingWrites && $this->switch);
        $proofs = $this->createStub(HostingDomainProofReader::class);
        $proofs->method('shows')->willReturnCallback(fn (): ?bool => $this->shown);
        $handler = new HostingCreateHandler(
            $this->services,
            $this->servers,
            $this->domains,
            $proofs,
            new CircuitBreakingHostingAccounts($this->accounts, $this->circuit),
            new HostingWriteGuard(true, $switches),
            AuditFixtures::trail($this->audit),
            $this->clock,
        );
        self::assertSame(JobKind::HostingCreate, $handler->kind());

        return $handler->run(new ClaimedJob(str_repeat('d', 32), self::ORDER, 2, JobKind::HostingCreate, 1, $uncertain, 'lease'));
    }

    /** @param list<HostingServerUnreadable|null> $faults */
    private function fail_(string $call, array $faults): void
    {
        $this->accounts->faults[$call] = $faults;
    }

    private static function down(): HostingServerUnreadable
    {
        return new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
    }

    private function assertNothingMade(): void
    {
        self::assertSame([], $this->accounts->created);
        self::assertSame([], $this->services->services);
    }

    public function testTheAccountIsMadeOnTheEmptiestServerAndPaidForOneTerm(): void
    {
        $outcome = $this->run_();

        $service = array_values($this->services->services)[0];
        self::assertSame([JobOutcome::SUCCEEDED, $service->id], [$outcome->result, $outcome->providerRef]);
        self::assertSame([str_repeat('2', 32), ServiceState::Active, 'shop-test.com'], [$service->serverId, $service->state, $service->domain]);
        self::assertTrue(HostingUserName::isValid($service->userName));
        self::assertSame('2027-02-28', $this->services->paidUntil[$service->id]->format('Y-m-d'), 'a month after 31 January');
        self::assertCount(1, $this->accounts->created);
        $sent = $this->accounts->created[0];
        self::assertSame([$service->userName, 'shop-test.com', 'paxofi_starter', 'alice@example.test'], [$sent->userName, $sent->domain, $sent->package, $sent->contactEmail]);
        self::assertSame(['name', 'find', 'create', 'find'], $this->accounts->calls);
        self::assertSame(AuditEventType::HOSTING_SERVICE_CREATED, $this->audit->events[0]->type);
        self::assertStringNotContainsString('shop-test.com', json_encode($this->audit->events[0]->details, JSON_THROW_ON_ERROR));

        self::assertSame(JobOutcome::SUCCEEDED, $this->run_()->result, 'a crash after the record');
        self::assertCount(1, $this->accounts->created);
    }

    /** H-06: the account exists but the answer was lost. */
    public function testALostAnswerNeverMakesASecondAccount(): void
    {
        $this->accounts->createsAnyway = true;
        $this->fail_('create', [self::down()]);
        $first = $this->run_();
        self::assertSame([JobOutcome::RETRY, 'server_unreachable', true], [$first->result, $first->code, $first->uncertain]);

        self::assertSame(JobOutcome::SUCCEEDED, $this->run_(uncertain: true)->result);
        self::assertCount(1, $this->accounts->created);
        self::assertCount(1, $this->services->services);
    }

    /** The server said yes, but the check after it did not answer. */
    public function testOnlyTheCheckMakesTheServiceActive(): void
    {
        $this->fail_('find', [null, self::down()]);
        $outcome = $this->run_();
        self::assertSame([JobOutcome::RETRY, 'account_unconfirmed', true], [$outcome->result, $outcome->code, $outcome->uncertain]);
        self::assertSame(ServiceState::Creating, array_values($this->services->services)[0]->state);
        self::assertSame(JobOutcome::SUCCEEDED, $this->run_(uncertain: true)->result);
        self::assertCount(1, $this->accounts->created);
    }

    public function testAnAccountThatDiffersGoesToStaff(): void
    {
        $this->fail_('create', [self::down()]);
        $this->run_();
        $user = array_values($this->services->services)[0]->userName;
        foreach ([new FoundHostingAccount('else-test.com', 'paxofi_starter'), new FoundHostingAccount('shop-test.com', 'paxofi_pro')] as $found) {
            $this->accounts->accounts[$user] = $found;
            self::assertSame('account_differs', $this->run_(uncertain: true)->code);
        }
        self::assertSame(ServiceState::Creating, $this->services->services[array_key_first($this->services->services)]->state);
    }

    public function testARefusalGoesToStaffAndIsCertain(): void
    {
        $this->fail_('create', [new HostingServerUnreadable(HostingServerUnreadable::REFUSED)]);
        $outcome = $this->run_();
        self::assertSame([JobOutcome::NEEDS_STAFF, 'server_refused', false], [$outcome->result, $outcome->code, $outcome->uncertain]);
    }

    /** @return iterable<string, array{?JobState, string, string}> */
    public static function registrations(): iterable
    {
        yield 'queued' => [JobState::Queued, JobOutcome::WAITING, 'waiting_for_domain'];
        yield 'running' => [JobState::Running, JobOutcome::WAITING, 'waiting_for_domain'];
        yield 'with staff' => [JobState::NeedsStaff, JobOutcome::WAITING, 'waiting_for_domain'];
        yield 'failed' => [JobState::Failed, JobOutcome::FAILED, 'domain_not_registered'];
        yield 'missing' => [null, JobOutcome::NEEDS_STAFF, 'line_missing'];
    }

    /** HO-10. */
    #[DataProvider('registrations')]
    public function testItWaitsForTheDomainOfTheSameOrder(?JobState $state, string $result, string $code): void
    {
        $this->line(DomainSource::Cart, $state);
        $outcome = $this->run_();
        self::assertSame([$result, $code], [$outcome->result, $outcome->code]);
        $this->assertNothingMade();
        self::assertSame([], $this->accounts->calls);
    }

    public function testItStartsOnceTheDomainIsRegistered(): void
    {
        $this->line(DomainSource::Cart, JobState::Succeeded);
        self::assertSame(JobOutcome::SUCCEEDED, $this->run_()->result);
    }

    public function testADomainNoLongerActiveGoesToStaff(): void
    {
        $this->domains->owned = [];
        self::assertSame('domain_not_active', $this->run_()->code);
        $this->assertNothingMade();
    }

    /** HO-8, H-05: read again just before the account is made. */
    public function testAnOutsideDomainIsProvenAgain(): void
    {
        $this->line(DomainSource::Outside);
        self::assertSame('domain_unproven', $this->run_()->code, 'no proof at all');
        $this->domains->addProof(new HostingDomainProof(str_repeat('e', 32), self::ALICE, 'shop-test.com', str_repeat('f', 32)), $this->clock->now());
        $this->shown = false;
        self::assertSame('domain_unproven', $this->run_()->code);
        $this->shown = null;
        self::assertSame([JobOutcome::RETRY, 'proof_no_answer'], [$this->run_()->result, $this->run_()->code]);
        $this->assertNothingMade();
        $this->shown = true;
        self::assertSame(JobOutcome::SUCCEEDED, $this->run_()->result);
    }

    public function testTheSwitchStopsCreatingButNotTheCheckOfAnEarlierAttempt(): void
    {
        $this->switch = false;
        self::assertSame('hosting_writes_off', $this->run_()->code);
        $this->assertNothingMade();

        $this->switch = true;
        $this->accounts->createsAnyway = true;
        $this->fail_('create', [self::down()]);
        $this->run_();
        $this->switch = false;
        self::assertSame(JobOutcome::SUCCEEDED, $this->run_(uncertain: true)->result, 'the account already exists');
    }

    public function testNoServerWithRoomGoesToStaff(): void
    {
        $this->servers->servers = [];
        $this->server('3', 90);
        $this->server('4', 10, ['paxofi_pro']);
        $this->server('5', 10, state: ServerState::Draining);
        self::assertSame('no_server_room', $this->run_()->code);

        $this->server('6', 10);
        $this->clock->advance('+31 minutes');
        self::assertSame('no_server_room', $this->run_()->code, 'the reading is too old');
        $this->assertNothingMade();
    }

    /** H-10: accounts made since the last reading count too. */
    public function testOurOwnAccountsCountTowardsTheLimit(): void
    {
        $this->servers->servers = [];
        $this->server('7', 10, max: 1);
        self::assertSame(JobOutcome::SUCCEEDED, $this->run_()->result);
        $this->services->lines['x:2'] = $this->services->lines[self::ORDER . ':2'];
        $this->services->state(array_key_first($this->services->services) ?? '', ServiceState::Abandoned);
        self::assertSame('no_server_room', $this->run_()->code);
    }

    public function testTakenNamesAreTriedAgainAndATakenDomainGoesToStaff(): void
    {
        $this->accounts->takenNames = 2;
        $this->services->refusals = [HostingServiceStore::USER_TAKEN];
        self::assertSame(JobOutcome::SUCCEEDED, $this->run_()->result);
        self::assertSame(['name', 'name', 'name', 'name', 'find', 'create', 'find'], $this->accounts->calls);

        $this->services->services = [];
        $this->services->refusals = [HostingServiceStore::DOMAIN_TAKEN];
        self::assertSame('already_hosted', $this->run_()->code);
        $this->services->refusals = [];
        $this->accounts->takenNames = 99;
        self::assertSame([JobOutcome::RETRY, 'no_user_name'], [$this->run_()->result, $this->run_()->code]);
    }

    /** H-09, HO-11: each server has its own breaker. */
    public function testAServerWhoseBreakerIsOpenIsNotCalled(): void
    {
        $key = CircuitBreakingHostingAccounts::key(new HostingServer(str_repeat('2', 32), 'x', 'x.test', ServerState::Open, 1, 10));
        self::assertLessThanOrEqual(32, strlen($key));
        $this->circuit = new RecordingCircuit([$key => 300]);
        $outcome = $this->run_();
        self::assertSame([JobOutcome::DEFERRED, 'server_paused', 300], [$outcome->result, $outcome->code, $outcome->deferSeconds]);
        self::assertSame([], $this->accounts->calls);

        $this->circuit = new RecordingCircuit();
        $this->fail_('name', [self::down(), new HostingServerUnreadable(HostingServerUnreadable::BAD_ANSWER)]);
        self::assertSame([JobOutcome::RETRY, false], [$this->run_()->result, $this->run_()->uncertain]);
        self::assertSame([[$key, 'retry', 'transport'], [$key, 'retry', 'reply_unreadable']], array_slice($this->circuit->records, 0, 2));
    }

    public function testAMissingLineOrOwnerGoesToStaff(): void
    {
        $this->line(DomainSource::Account, email: null);
        $codes = [$this->run_()->code];
        $this->services->lines = [];
        $codes[] = $this->run_()->code;
        self::assertSame(['line_missing', 'line_missing'], $codes);
    }

    public function testProductionAlsoNeedsTheDeploySetting(): void
    {
        self::assertSame([false, true, true], [HostingWriteGuard::ceiling('', 'production'), HostingWriteGuard::ceiling('enabled', 'production'), HostingWriteGuard::ceiling('', 'staging')]);
        $on = $this->createStub(SwitchReader::class);
        $on->method('isOn')->willReturn(true);
        self::assertFalse((new HostingWriteGuard(false, $on))->allows());
    }
}
