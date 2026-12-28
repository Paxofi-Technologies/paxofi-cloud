<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PaxofiCloud\Application\Domains\Existing\ExistingDomainReads;
use PaxofiCloud\Infrastructure\Domains\ContactVault;
use PaxofiCloud\Infrastructure\Domains\MysqlRenewalGuardStore;
use PaxofiCloud\Infrastructure\Domains\MysqlSharedEmailStore;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\Contacts\ContactChangeRequestResult;
use PaxofiCloud\Application\Domains\Contacts\DomainContact;
use PaxofiCloud\Application\Domains\Contacts\NewContactChange;
use PaxofiCloud\Application\Domains\Dns\DnsEdit;
use PaxofiCloud\Application\Domains\Dns\DnsEditPlan;
use PaxofiCloud\Application\Domains\Dns\DnsEditResult;
use PaxofiCloud\Application\Domains\Existing\DomainAssignments;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainLinker;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainRefused;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainsAdmin;
use PaxofiCloud\Application\Domains\NameServers\NameServerRequestResult;
use PaxofiCloud\Application\Domains\NameServers\NewNameServerChange;
use PaxofiCloud\Application\Domains\Privacy\NewPrivacyChange;
use PaxofiCloud\Application\Domains\Privacy\PrivacyRequestResult;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Domains\TransferOut\LockRequestResult;
use PaxofiCloud\Application\Domains\TransferOut\NewLockRequest;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDnsZoneStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAbuseHoldStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAssignmentStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainContactStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainExpiryReminderStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainLocks;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainNameServerStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Domains\MysqlExistingDomainStore;
use PaxofiCloud\Infrastructure\Domains\MysqlStaffDnsStore;
use PaxofiCloud\Infrastructure\Domains\MysqlVerificationReminderStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedRegistrar;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingCircuit;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedDomainLister;
use PaxofiCloud\Tests\Support\ScriptedDomainReader;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;

/** Staff give a domain we already hold to its customer, on MySQL (migration 0078; THREAT-MODEL-EXISTING-DOMAINS.md ED-11 to ED-16, ED-18, ED-22; E-05, E-07, E-08, E-11). */
final class DomainAssignmentsIntegrationTest extends IntegrationTestCase
{
    private const string ONE = 'a0000000000000000000000000000001';
    private const string TWO = 'a0000000000000000000000000000002';
    private const string SUPPORT = 'e0000000000000000000000000000000';
    private const string ADA = 'c0000000000000000000000000000001';
    private const string BOB = 'c0000000000000000000000000000002';
    private const string ADA_ID = 'd0000000000000000000000000000001';
    private const string PROOF = 'Bank transfer 4471 and ID seen';
    private const string CODE = '123456';

    private Connection $connection;
    private Repository $repository;
    private TransactionManager $transactions;
    private MysqlDomainAssignmentStore $store;
    private MysqlExistingDomainStore $entries;
    private MysqlDomainPrivacyStore $domains;
    private MutableClock $clock;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private DomainAssignments $assignments;
    private ExistingDomainsAdmin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $this->repository = Resolve::get($container, Repository::class);
        $this->connection = Resolve::get($container, Connection::class);
        $this->transactions = Resolve::get($container, TransactionManager::class);
        (new Migrator($this->connection, $this->repository, new MysqlAdvisoryLock($this->repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->store = new MysqlDomainAssignmentStore($this->connection, $this->repository, $this->transactions);
        $this->entries = new MysqlExistingDomainStore($this->connection, $this->repository, $this->transactions);
        $this->domains = new MysqlDomainPrivacyStore($this->connection, $this->repository, $this->transactions);
        // The domain pages compare with the database's own clock, so this one starts at the real time.
        $this->clock = new MutableClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::ONE, 'active', StaffRole::ProvisioningOperator);
        $directory->add(self::TWO, 'active', StaffRole::SuperAdmin);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $trail = AuditFixtures::trail($this->audit);
        $authorizer = new StaffAuthorizer($directory, $trail);
        $this->assignments = new DomainAssignments($authorizer, $this->store, new ScriptedRateLimiter(), static fn (string $staffId, string $code): bool => $code === self::CODE, $this->outbox, $trail, $this->clock, new MysqlSharedEmailStore($this->connection, $this->repository));
        $this->admin = new ExistingDomainsAdmin($authorizer, $this->entries, $this->store, new ScriptedRateLimiter(), $trail, $this->clock, true, new MysqlSharedEmailStore($this->connection, $this->repository), new MysqlRenewalGuardStore($this->connection, $this->repository));

        $pdo = self::pdo();
        foreach ([[self::ADA, self::ADA_ID, 'ada@example.ng', 'Ada Obi', true], [self::BOB, 'd0000000000000000000000000000002', 'bob@example.ng', 'Bob 100% Ltd', false]] as [$account, $identity, $email, $name, $verified]) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', ?)")->execute([$account, $name]);
            $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
                VALUES (?, ?, ?, ?, '+2348000000000', '\$argon2id\$x', ?, 'v1', NOW(6), ?)")->execute([$identity, $email, hash('sha256', $email), $name, $verified ? 'active' : 'pending_verification', $verified ? '2026-01-01 00:00:00' : null]);
            $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([$account, $identity]);
        }
    }

    private function linker(ScriptedDomainReader|SimulatedRegistrar $reader, ?ScriptedDomainLister $lister = null, string $appEnv = 'testing', ?RecordingCircuit $circuit = null): ExistingDomainLinker
    {
        return new ExistingDomainLinker($this->store, new ExistingDomainReads([$reader], $lister === null ? [] : [$lister], $circuit ?? new RecordingCircuit(), $appEnv), $this->outbox, AuditFixtures::trail($this->audit), $this->clock);
    }

    /** Puts a domain in the list the way staff do, by its name. */
    private function entry(string $name = 'old-shop.com', string $registrar = 'dynadot', ?string $hint = null): string
    {
        self::assertTrue($this->store->requestCheck($registrar, $name, self::ONE, $this->clock->now()));
        $this->store->saveCheck($registrar, $name, DomainReading::FOUND, new \DateTimeImmutable('2027-05-01T00:00:00Z'), $this->clock->now());
        if ($hint !== null) {
            self::pdo()->prepare('UPDATE registrar_domains SET owner_hint = ?, owner_read_at = NOW(6) WHERE name = ?')->execute([$hint, $name]);
        }

        return $this->entries->search('waiting', $registrar, $name, 1)[0]['id'];
    }

    private function propose(string $entry, string $account = self::ADA): string
    {
        $this->assignments->assign(self::ONE, AuditFixtures::client(), ['domain_id' => $entry, 'account_id' => $account, 'proof' => self::PROOF, 'code' => self::CODE]);
        $id = self::column("SELECT id FROM domain_assignments WHERE open_id = '{$entry}'");
        self::assertIsString($id);

        return $id;
    }

    private function decide(string $id, bool $approve = true, string $staff = self::TWO): void
    {
        $this->assignments->decide($staff, AuditFixtures::client(), ['id' => $id, 'approve' => $approve, 'code' => self::CODE]);
    }

    /** @return string the customer's domain id */
    private function linked(string $name = 'old-shop.com', string $registrar = 'dynadot'): string
    {
        $this->decide($this->propose($this->entry($name, $registrar)));
        self::assertSame(1, $this->linker(new ScriptedDomainReader($registrar))->runOnce());
        $id = self::column("SELECT id FROM domains WHERE name = '{$name}' ORDER BY registered_at DESC LIMIT 1");
        self::assertIsString($id);

        return $id;
    }

    /** @param \Closure(): mixed $change */
    private static function refusal(\Closure $change): string
    {
        try {
            $change();
        } catch (ExistingDomainRefused $e) {
            return $e->reason;
        } catch (StaffPermissionDenied) {
            return 'denied';
        }

        return 'accepted';
    }

    private static function column(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    /** @return array<string, array{string}> */
    public static function registrars(): array
    {
        return array_map(static fn (string $r): array => [$r], array_combine(array_keys(ExistingDomainsAdmin::REGISTRARS), array_keys(ExistingDomainsAdmin::REGISTRARS)));
    }

    #[DataProvider('registrars')]
    public function testADomainAtAnyRegistrarIsAddedByNameAssignedAndShownToItsCustomer(string $registrar): void
    {
        $client = AuditFixtures::client();
        $worker = $this->linker(new SimulatedRegistrar($registrar, 'testing'));
        $this->assignments->check(self::ONE, $client, ['registrar' => $registrar, 'name' => ' Old-Shop.com ']);
        self::assertSame([1, 0], [$worker->runOnce(), $worker->runOnce()]);
        $overview = $this->admin->overview(self::ONE, $client, ['registrar' => $registrar]);
        $domains = $overview['domains'];
        self::assertIsArray($domains);
        self::assertSame(['old-shop.com'], array_column($domains, 'name'));
        $this->decide($this->propose($this->entries->search('waiting', null, '', 1)[0]['id']));
        self::assertSame(1, $worker->runOnce());

        $id = self::column('SELECT id FROM domains');
        self::assertIsString($id);
        $domain = $this->domains->find(self::ADA, $id);
        self::assertSame(['old-shop.com', $registrar, true, null, false, true], [$domain?->name, $domain?->registrar, $domain?->existing, $domain?->orderId, $domain?->privacyKnown, $domain?->expiryConfirmed()]);
        self::assertNull($this->domains->find(self::BOB, $id), 'another customer never sees it');
        self::assertCount(1, $this->domains->forAccount(self::ADA, 10, 0));
        self::assertSame([], $this->entries->search('waiting', null, '', 10));
        $assigned = $this->store->assigned($registrar, 'old', 10);
        self::assertSame([['old-shop.com', 'ada@example.ng', self::ADA], 1], [[$assigned[0]['name'], $assigned[0]['customer_email'], $assigned[0]['account_id']], $this->store->countAssigned()]);
    }

    public function testNothingIsAssignedWithoutASecondPersonAFreshCodeAndProof(): void
    {
        $client = AuditFixtures::client();
        $entry = $this->entry();
        $input = ['domain_id' => $entry, 'account_id' => self::ADA, 'proof' => self::PROOF, 'code' => self::CODE];
        self::assertSame(['denied', 'step_up_failed', 'invalid', 'invalid', 'invalid', 'customer_not_ready', 'customer_not_ready', 'not_found'], [
            self::refusal(fn () => $this->assignments->assign(self::SUPPORT, $client, $input)),
            self::refusal(fn () => $this->assignments->assign(self::ONE, $client, ['code' => '000000'] + $input)),
            self::refusal(fn () => $this->assignments->assign(self::ONE, $client, ['proof' => 'short'] + $input)),
            self::refusal(fn () => $this->assignments->assign(self::ONE, $client, ['proof' => "two\nlines of proof"] + $input)),
            self::refusal(fn () => $this->assignments->assign(self::ONE, $client, $input + ['force' => true])),
            self::refusal(fn () => $this->assignments->assign(self::ONE, $client, ['account_id' => self::BOB] + $input)),
            self::refusal(fn () => $this->assignments->assign(self::ONE, $client, ['account_id' => str_repeat('f', 32)] + $input)),
            self::refusal(fn () => $this->assignments->assign(self::ONE, $client, ['domain_id' => str_repeat('f', 32)] + $input)),
        ]);
        $proposal = $this->propose($entry);
        self::assertSame(['proposal_pending', 'same_staff', 'denied'], [
            self::refusal(fn () => $this->assignments->assign(self::TWO, $client, $input)),
            self::refusal(fn () => $this->decide($proposal, true, self::ONE)),
            self::refusal(fn () => $this->decide($proposal, true, self::SUPPORT)),
        ]);
        self::assertSame(0, $this->linker(new ScriptedDomainReader('dynadot'))->runOnce(), 'E-05: not before the second person');
        try {
            self::pdo()->exec("UPDATE domain_assignments SET state = 'approved', decided_by = proposed_by, decided_at = NOW(6)");
            self::fail('The table let one person do both.');
        } catch (\PDOException $e) {
            self::assertSame(3819, $e->errorInfo[1] ?? null);
        }
        $this->decide($proposal, false, self::ONE);
        self::assertSame(['not_found', 'accepted'], [self::refusal(fn () => $this->decide($proposal)), self::refusal(fn () => $this->propose($entry))], 'taken back, then proposed again');

        // Support sees neither the proof nor who is behind it.
        self::assertSame([], $this->admin->overview(self::SUPPORT, $client, [])['proposals']);
        $mine = $this->admin->overview(self::ONE, $client, [])['proposals'];
        self::assertIsArray($mine);
        self::assertSame([[true], [self::PROOF]], [array_column($mine, 'mine'), array_column($mine, 'proof')]);
        self::assertSame([], array_column($mine, 'proposed_by'));
        // ED-21: ids and codes only.
        self::assertStringNotContainsString('Bank transfer', json_encode($this->audit->events, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    public function testStaffFindTheCustomerByEmailNameOrAccount(): void
    {
        $find = fn (string $text): array => array_column($this->assignments->customers(self::ONE, AuditFixtures::client(), ['search' => $text]), 'ready', 'owner_email');
        self::assertSame([['ada@example.ng' => true], ['ada@example.ng' => true], ['bob@example.ng' => false], ['bob@example.ng' => false], []], [$find('ADA@example.ng'), $find('da ob'), $find(self::BOB), $find('100%'), $find('%%%')]);
        self::assertSame(['invalid', 'denied'], [
            self::refusal(fn () => $this->assignments->customers(self::ONE, AuditFixtures::client(), ['search' => 'ab'])),
            self::refusal(fn () => $this->assignments->customers(self::SUPPORT, AuditFixtures::client(), ['search' => 'ada'])),
        ]);
        self::assertStringNotContainsString('ada@', json_encode($this->audit->events, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    public function testTheOwnersAreToldInTheSameStepOnTheLiveSite(): void
    {
        $lister = new ScriptedDomainLister('namecheap', false);
        $lister->domains = ['old-shop.com' => 'Old.Owner@gmail.com', 'same.com' => 'ADA@example.ng'];
        $reader = new ScriptedDomainReader('namecheap', false);
        $this->decide($this->propose($this->entry('old-shop.com', 'namecheap', 'o•••@g•••.com')));
        self::assertSame(0, $this->linker($reader, $lister, 'staging')->runOnce(), 'ED-5: a test site never links a real domain');
        self::assertSame(1, $this->linker($reader, $lister, 'production')->runOnce());
        self::assertSame([['ada@example.ng', 'account', 'Ada Obi'], ['Old.Owner@gmail.com', 'registrant', '']], array_map(static fn (array $q): array => [$q['to'], $q['parameters']['to'] ?? null, $q['parameters']['name'] ?? null], $this->outbox->queued));
        self::assertSame(EmailTemplates::DOMAIN_LINKED, $this->outbox->queued[0]['template']);
        $this->outbox->queued = [];
        $this->decide($this->propose($this->entry('same.com', 'namecheap', 'a•••@e•••.ng')));
        $this->linker($reader, $lister, 'production')->runOnce();
        self::assertCount(1, $this->outbox->queued, 'one email when both are the same address');
        $written = json_encode($this->audit->events, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);
        self::assertStringNotContainsStringIgnoringCase('old.owner', $written);
    }

    public function testALinkFailsWhenTheRegistrarSaysSomethingElse(): void
    {
        $reader = new ScriptedDomainReader('namecheap');
        $reader->answers = ['gone.com' => DomainReading::notAtRegistrar(), 'expired.com' => DomainReading::found($this->clock->now()->modify('-1 day'))];
        $lister = new ScriptedDomainLister('namecheap');
        $lister->domains = ['sold.com' => 'new@example.com', 'gone.com' => null, 'expired.com' => null];
        foreach (['gone.com' => null, 'expired.com' => null, 'sold.com' => 'o•••@g•••.com'] as $name => $hint) {
            $this->decide($this->propose($this->entry($name, 'namecheap', $hint)));
            $this->linker($reader, $lister)->runOnce();
        }
        $failed = array_column($this->store->open($this->clock->now()->modify('-1 hour'), 10), 'code', 'domain');
        ksort($failed);
        self::assertSame(['expired.com' => 'domain_expired', 'gone.com' => 'not_at_registrar', 'sold.com' => 'owner_changed'], $failed);
        self::assertEquals(0, self::column('SELECT COUNT(*) FROM domains'));
        self::assertSame([], $this->outbox->queued);
        self::assertSame(3, count(array_keys($this->audit->types(), AuditEventType::EXISTING_DOMAIN_LINK_FAILED, true)));
    }

    public function testAnUnansweredReadIsTriedAgainForAnHourThenFails(): void
    {
        $reader = new ScriptedDomainReader('go54');
        $reader->answers = ['old-shop.com' => new \RuntimeException('timeout')];
        $this->decide($this->propose($this->entry('old-shop.com', 'go54')));
        self::assertSame(0, $this->linker($reader, circuit: new RecordingCircuit(['go54' => 60]))->runOnce(), 'an open breaker costs no attempt');
        $worker = $this->linker($reader);
        $runs = [];
        for ($i = 0; $i < 14; $i++) {
            $runs[] = $worker->runOnce();
            $this->clock->advance('+5 minutes');
        }
        self::assertSame(ExistingDomainLinker::ATTEMPTS, array_sum($runs));
        self::assertSame(['failed', 'registrar_error'], [self::column('SELECT state FROM domain_assignments'), self::column('SELECT last_code FROM domain_assignments')]);
        // It can be proposed again, and works once the registrar answers.
        $reader->answers = [];
        $this->decide($this->propose($this->entries->search('waiting', null, '', 1)[0]['id']));
        self::assertSame(1, $worker->runOnce());
        self::assertEquals(1, self::column('SELECT COUNT(*) FROM domains'));
    }

    public function testADomainHasOneCustomerAtATime(): void
    {
        $first = $this->entry('old-shop.com', 'dynadot');
        $second = $this->entry('old-shop.com', 'namecheap');
        $one = $this->propose($first);
        $two = $this->propose($second);
        $this->decide($one);
        $this->decide($two);
        $this->linker(new ScriptedDomainReader('dynadot'))->runOnce();
        $this->linker(new ScriptedDomainReader('namecheap'))->runOnce();
        self::assertEquals(1, self::column('SELECT COUNT(*) FROM domains'), 'E-07');
        self::assertSame('already_here', self::column("SELECT last_code FROM domain_assignments WHERE state = 'failed'"));
        self::assertSame(['already_here', 'already_here'], [
            self::refusal(fn () => $this->propose($first)),
            self::refusal(fn () => $this->assignments->check(self::ONE, AuditFixtures::client(), ['registrar' => 'spaceship', 'name' => 'old-shop.com'])),
        ]);
    }

    public function testHiddenOrInactiveDomainsAreNotAssigned(): void
    {
        $entry = $this->entry();
        $proposal = $this->propose($entry);
        $this->entries->hide($entry, true, self::ONE, $this->clock->now());
        self::assertSame(['domain_unavailable'], [self::refusal(fn () => $this->decide($proposal))]);
    }

    public function testACheckByNameSaysWhenItIsNotThere(): void
    {
        $client = AuditFixtures::client();
        self::assertSame(['invalid', 'invalid', 'denied'], [
            self::refusal(fn () => $this->assignments->check(self::ONE, $client, ['registrar' => 'evil', 'name' => 'a.com'])),
            self::refusal(fn () => $this->assignments->check(self::ONE, $client, ['registrar' => 'go54', 'name' => 'not a name'])),
            self::refusal(fn () => $this->assignments->check(self::SUPPORT, $client, ['registrar' => 'go54', 'name' => 'a.com'])),
        ]);
        $reader = new ScriptedDomainReader('go54');
        $reader->answers = ['a.com' => DomainReading::notAtRegistrar(), 'b.com' => DomainReading::unknown(DomainReading::RATE_LIMITED)];
        foreach (['a.com', 'b.com'] as $name) {
            $this->assignments->check(self::ONE, $client, ['registrar' => 'go54', 'name' => $name]);
        }
        $worker = $this->linker($reader);
        self::assertSame([1, 1, 0], [$worker->runOnce(), $worker->runOnce(), $worker->runOnce()]);
        $results = array_column($this->store->checks($this->clock->now()->modify('-1 hour'), 10), 'result', 'name');
        ksort($results);
        self::assertSame(['a.com' => 'not_at_registrar', 'b.com' => 'rate_limited'], $results);
        self::assertSame([], $this->entries->search('waiting', null, '', 10));
    }

    /** E-08, E-11: everything a customer or the staff can do with a domain works for one that has no order. */
    public function testEveryDomainChangeWorksForADomainWithoutAnOrder(): void
    {
        $id = $this->linked();
        $now = $this->clock->now();
        $locks = new MysqlDomainLocks($this->connection, $this->repository, $this->transactions, $this->domains);
        $contacts = new MysqlDomainContactStore($this->connection, $this->repository, $this->transactions, ContactVault::fromProcessEnvironment());
        $nameServers = new MysqlDomainNameServerStore($this->connection, $this->repository, $this->transactions, $this->domains);
        $zones = new MysqlDnsZoneStore($this->connection, $this->repository, $this->transactions, $this->domains);
        $holds = new MysqlDomainAbuseHoldStore($this->connection, $this->repository, $this->transactions);
        $unlock = fn (string $account = self::ADA): LockRequestResult => $locks->add(new NewLockRequest($id, $account, 'unlock', self::ADA_ID, $this->clock->now()), ['dynadot:simulated'], 5, 86400);
        $contact = DomainContact::fromInput(['full_name' => 'Ada Obi', 'email' => 'ada@example.ng', 'phone' => '+2348000000000', 'address_line1' => '1 Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG']);
        $changeContact = fn (string $account = self::ADA): ContactChangeRequestResult => $contacts->add(new NewContactChange($id, $account, $contact, self::ADA_ID, $this->clock->now(), ['dynadot:simulated']), 3, 86400);
        $dns = fn (): DnsEditResult => $zones->apply(DnsEdit::add($id, self::ADA, self::ADA_ID, DnsRecord::parse(['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1'], 'old-shop.com'), $this->clock->now()), 500, 120, 3600);

        // ED-12: a week's quiet for what could take the domain away; the worker never locks or renews it unasked.
        self::assertSame([LockRequestResult::RECENTLY_LINKED, ContactChangeRequestResult::RECENTLY_LINKED, DnsEditResult::UNAVAILABLE], [$unlock()->result, $changeContact()->result, $dns()->result]);
        $owned = $this->domains->find(self::ADA, $id);
        self::assertNotNull($owned);
        self::assertSame(DnsEditPlan::ELSEWHERE, DnsEditPlan::unavailable($owned, $now));
        self::assertSame([], $locks->neverLocked(['dynadot:simulated'], 10));
        self::assertSame([], (new MysqlVerificationReminderStore($this->connection, $this->repository, $this->transactions, ContactVault::fromProcessEnvironment()))->due($now, 10));
        self::assertEquals(0, self::column('SELECT COUNT(*) FROM domain_auto_renew'));

        // Privacy: the first choice is always sent, as we do not know the present one.
        $privacy = fn (WhoisPrivacy $p, ?string $account = self::ADA): PrivacyRequestResult => $this->domains->add(new NewPrivacyChange($id, $account, $p, NewPrivacyChange::CUSTOMER, self::ADA_ID, null, $p === WhoisPrivacy::Public ? $this->clock->now() : null, $this->clock->now()), 5, 86400);
        self::assertSame([PrivacyRequestResult::NOT_FOUND, PrivacyRequestResult::ADDED], [$privacy(WhoisPrivacy::Private, self::BOB)->result, $privacy(WhoisPrivacy::Private)->result]);
        $claimed = $this->domains->claim($now, 600);
        self::assertSame($id, $claimed?->orderId, 'an alert names the domain');
        self::assertTrue($this->domains->finish($claimed, JobState::Succeeded, null, null, $now));
        self::assertTrue($this->domains->find(self::ADA, $id)?->privacyKnown);

        self::assertSame(NameServerRequestResult::ADDED, $nameServers->add(new NewNameServerChange($id, self::ADA, ['ns1.example.net', 'ns2.example.net'], self::ADA_ID, $now), 5, 86400)->result);
        $change = $nameServers->claim($now, 600);
        self::assertNotNull($change);
        self::assertTrue($nameServers->finish($change, JobState::Succeeded, null, null, $now));

        $this->clock->advance('+8 days');
        self::assertSame([LockRequestResult::NOT_FOUND, LockRequestResult::ADDED], [$unlock(self::BOB)->result, $unlock()->result]);
        $lock = $locks->claim($this->clock->now(), 600);
        self::assertNotNull($lock);
        self::assertTrue($locks->finish($lock, JobState::Succeeded, null, null, $this->clock->now()));
        self::assertSame([ContactChangeRequestResult::NOT_FOUND, ContactChangeRequestResult::ADDED], [$changeContact(self::BOB)->result, $changeContact()->result]);
        $contactChange = $contacts->claim($this->clock->now(), 600);
        self::assertNotNull($contactChange);
        self::assertTrue($contacts->finish($contactChange, JobState::Succeeded, null, null, $this->clock->now()));

        $holder = (new MysqlStaffDnsStore($this->connection, $this->repository, $this->transactions, $this->domains))->holder($id);
        self::assertNull($holder['order_number']);
        self::assertSame('done', $holds->place($id, 'phishing', 'Reported', self::ONE, $now)->result);
        self::assertSame('phishing', $this->domains->find(self::ADA, $id)?->abuseHold?->category);
        $reminders = new MysqlDomainExpiryReminderStore($this->connection, $this->repository, $this->transactions);
        self::assertSame(['old-shop.com'], array_map(static fn (object $d): string => $d->name, $reminders->due(new \DateTimeImmutable('2027-04-28T00:00:00Z'), 10)));
    }

    public function testARenewalIsSoldOnlyWhileTheRegistrarsDateIsFresh(): void
    {
        $id = $this->linked();
        self::assertTrue($this->domains->find(self::ADA, $id)?->expiryConfirmed());
        self::pdo()->exec('UPDATE domain_registry_reads SET read_at = read_at - INTERVAL 80 HOUR');
        self::assertFalse($this->domains->find(self::ADA, $id)?->expiryConfirmed(), 'E-08');
        self::pdo()->exec("UPDATE domain_registry_reads SET read_at = UTC_TIMESTAMP(6), registry_expiry = '2028-05-01'");
        self::assertFalse($this->domains->find(self::ADA, $id)?->expiryConfirmed(), 'renewed by hand at the registrar');
    }

    public function testTwoStaffTakeADomainOutAgain(): void
    {
        $id = $this->linked();
        $client = AuditFixtures::client();
        $entry = $this->store->assigned(null, '', 1)[0]['id'];
        $input = ['domain_id' => $entry, 'proof' => 'Linked to the wrong customer', 'code' => self::CODE];
        $holds = new MysqlDomainAbuseHoldStore($this->connection, $this->repository, $this->transactions);
        $holds->place($id, 'phishing', 'Reported', self::ONE, $this->clock->now());
        self::assertSame(['domain_busy'], [self::refusal(fn () => $this->assignments->unassign(self::ONE, $client, $input))]);
        $holds->release($id, 'Resolved', self::TWO, $this->clock->now());
        $this->assignments->unassign(self::ONE, $client, $input);
        $proposal = $this->store->open($this->clock->now(), 10)[0];
        self::assertSame(['unlink', 'same_staff'], [$proposal['kind'], self::refusal(fn () => $this->decide($proposal['id'], true, self::ONE))]);

        // A change that started meanwhile stops it.
        $this->domains->add(new NewPrivacyChange($id, self::ADA, WhoisPrivacy::Private, NewPrivacyChange::CUSTOMER, self::ADA_ID, null, null, $this->clock->now()), 5, 86400);
        self::assertSame('domain_busy', self::refusal(fn () => $this->decide($proposal['id'])));
        $claimed = $this->domains->claim($this->clock->now(), 600);
        self::assertNotNull($claimed);
        $this->domains->finish($claimed, JobState::Succeeded, null, null, $this->clock->now());
        $this->outbox->queued = [];
        $this->decide($proposal['id']);

        self::assertSame([], $this->domains->forAccount(self::ADA, 10, 0));
        self::assertSame([['ada@example.ng', 'removed']], array_map(static fn (array $q): array => [$q['to'], $q['parameters']['to'] ?? null], $this->outbox->queued));
        self::assertSame([$entry], array_column($this->entries->search('waiting', null, '', 10), 'id'), 'free to assign again');
        self::assertSame(['domain_unavailable'], [self::refusal(fn () => $this->assignments->unassign(self::ONE, $client, $input))]);
        $this->clock->advance('+1 minute');
        $this->decide($this->propose($entry));
        self::assertSame(1, $this->linker(new ScriptedDomainReader('dynadot'))->runOnce());
        self::assertCount(1, $this->domains->forAccount(self::ADA, 10, 0));
    }

    /** ED-9, ED-21. */
    public function testStaffKeepTheListOfSharedEmailsWithAFreshCode(): void
    {
        $client = AuditFixtures::client();
        $change = fn (string $address, bool $shared, string $staff = self::ONE, string $code = self::CODE): string => self::refusal(
            fn () => $this->assignments->sharedEmail($staff, $client, ['address' => $address, 'shared' => $shared, 'code' => $code]),
        );
        self::assertSame(['denied', 'step_up_failed', 'invalid', 'invalid', 'invalid', 'accepted', 'accepted', 'already_shared', 'not_found'], [
            $change('info@paxofi.example', true, self::SUPPORT),
            $change('info@paxofi.example', true, self::ONE, '000000'),
            $change('paxofi.example', true),
            $change('@', true),
            $change('two@a.com b@c.com', true),
            $change(' Info@Paxofi.example ', true),
            $change('@paxofi.example', true),
            $change('info@paxofi.example', true),
            $change('other@paxofi.example', false),
        ]);
        self::assertSame(['@paxofi.example', 'info@paxofi.example'], $this->admin->overview(self::ONE, $client, [])['shared_emails']);
        self::assertSame([], $this->admin->overview(self::SUPPORT, $client, [])['shared_emails']);
        self::assertSame('accepted', $change('info@paxofi.example', false));
        self::assertSame(['@paxofi.example'], $this->admin->overview(self::ONE, $client, [])['shared_emails']);
        self::assertStringNotContainsString('paxofi.example', json_encode(array_map(static fn ($e): array => $e->details, $this->audit->events), JSON_THROW_ON_ERROR));
    }
}
