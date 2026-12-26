<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainClaims;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainClaimWorker;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainMatcher;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainReads;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainRefused;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainSync;
use PaxofiCloud\Application\Domains\Existing\OwnerEmailHash;
use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainClaimStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainMatchStore;
use PaxofiCloud\Infrastructure\Domains\MysqlExistingDomainStore;
use PaxofiCloud\Infrastructure\Domains\MysqlSharedEmailStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\CountingPasswordHasher;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingCircuit;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedDomainLister;
use PaxofiCloud\Tests\Support\ScriptedDomainReader;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;

/** Existing domains reach their customer by a confirmed email or a code, on MySQL (migration 0079; THREAT-MODEL-EXISTING-DOMAINS.md ED-8 to ED-10, ED-20; E-01 to E-04, E-07, E-09). */
final class ExistingDomainMatchingIntegrationTest extends IntegrationTestCase implements SwitchReader
{
    private const string ADA = 'c0000000000000000000000000000001';
    private const string BOB = 'c0000000000000000000000000000002';
    private const string STAFF = 'a0000000000000000000000000000001';

    private Connection $connection;
    private Repository $repository;
    private TransactionManager $transactions;
    private MysqlExistingDomainStore $entries;
    private MysqlSharedEmailStore $shared;
    private MutableClock $clock;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private ScriptedDomainLister $lister;
    private ScriptedDomainReader $reader;
    private ExistingDomainClaims $claims;
    private bool $on = true;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $this->repository = Resolve::get($container, Repository::class);
        $this->connection = Resolve::get($container, Connection::class);
        $this->transactions = Resolve::get($container, TransactionManager::class);
        (new Migrator($this->connection, $this->repository, new MysqlAdvisoryLock($this->repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->entries = new MysqlExistingDomainStore($this->connection, $this->repository, $this->transactions);
        $this->shared = new MysqlSharedEmailStore($this->connection, $this->repository);
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-26T09:00:00Z'));
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        // Not simulated, so the old owner is written to as in production.
        $this->lister = new ScriptedDomainLister('namecheap', false);
        $this->reader = new ScriptedDomainReader('namecheap', false);
        $this->claims = new ExistingDomainClaims($this->claimStore(), new ScriptedRateLimiter(), new CountingPasswordHasher(), AuditFixtures::trail($this->audit), $this->clock);
        $this->shared->add('@paxofi.example', self::STAFF, $this->clock->now());
        $this->customer(self::ADA, 'ada@example.ng', 'Ada Obi');
        $this->customer(self::BOB, 'bob@example.ng', 'Bob Eze');
    }

    public function isOn(OperatingSwitch $switch, string $scope = ''): bool
    {
        return $this->on && $switch === OperatingSwitch::DomainMatching;
    }

    private function claimStore(): MysqlDomainClaimStore
    {
        return new MysqlDomainClaimStore($this->connection, $this->repository, $this->transactions);
    }

    private function customer(string $account, string $email, string $name, bool $confirmed = true): void
    {
        $pdo = self::pdo();
        $identity = 'd' . substr($account, 1);
        $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', ?)")->execute([$account, $name]);
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, ?, ?, ?, '+2348000000000', '\$argon2id\$x', ?, 'v1', NOW(6), ?)")->execute([$identity, $email, hash('sha256', strtolower($email)), $name, $confirmed ? 'active' : 'pending_verification', $confirmed ? '2026-01-01 00:00:00' : null]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([$account, $identity]);
    }

    private function hash(string $keyId = 'k1'): OwnerEmailHash
    {
        return new OwnerEmailHash($keyId, str_repeat($keyId, 16));
    }

    private function reads(): ExistingDomainReads
    {
        return new ExistingDomainReads([$this->reader], [$this->lister], new RecordingCircuit(), 'production');
    }

    /**
     * Lists the domains and reads every owner.
     *
     * @param array<string, ?string> $domains
     */
    private function sync(array $domains, string $keyId = 'k1'): void
    {
        $this->lister->domains = $domains;
        $this->entries->request('namecheap', $this->clock->now());
        $sync = new ExistingDomainSync($this->entries, [$this->lister], new RecordingCircuit(), AuditFixtures::trail($this->audit), $this->clock, static function (int $ms): void {
        }, 'production', hash: $this->hash($keyId));
        for ($i = 0; $i < 8 && $sync->runOnce() > 0; $i++) {
        }
    }

    private function matcher(string $keyId = 'k1'): ExistingDomainMatcher
    {
        return new ExistingDomainMatcher(new MysqlDomainMatchStore($this->connection, $this->repository, $this->transactions), $this->shared, $this->reads(), $this->hash($keyId), $this, $this->outbox, AuditFixtures::trail($this->audit), $this->clock);
    }

    /** @return array<string, string> domain => account */
    private function match(string $keyId = 'k1'): array
    {
        $matcher = $this->matcher($keyId);
        for ($i = 0; $i < 20 && $matcher->runOnce() > 0; $i++) {
        }

        return $this->held();
    }

    /** @return array<string, string> domain => account */
    private function held(): array
    {
        $held = [];
        foreach ($this->rows('SELECT name, account_id FROM domains ORDER BY name') as [$name, $account]) {
            $held[(string) $name] = (string) $account;
        }

        return $held;
    }

    /** @return list<list<string|null>> */
    private function rows(string $sql): array
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);
        /** @var list<list<string|null>> $rows */
        $rows = $statement->fetchAll(\PDO::FETCH_NUM);

        return $rows;
    }

    private function work(): void
    {
        $worker = new ExistingDomainClaimWorker($this->claimStore(), $this->shared, $this->reads(), $this->hash(), new CountingPasswordHasher(), $this->outbox, AuditFixtures::trail($this->audit), $this->clock);
        for ($i = 0; $i < 10 && $worker->runOnce() > 0; $i++) {
        }
    }

    private function claim(string $domain, string $account = self::BOB): string
    {
        return $this->claims->request('d' . substr($account, 1), $account, AuditFixtures::client(), ['domain' => $domain]);
    }

    private function confirm(string $claim, string $code, string $account = self::BOB): string
    {
        try {
            $this->claims->confirm('d' . substr($account, 1), $account, AuditFixtures::client(), ['claim_id' => $claim, 'code' => $code]);
        } catch (ExistingDomainRefused $e) {
            return $e->reason;
        }

        return 'accepted';
    }

    /** @return list<array{string, string, array<string, string>}> address, template, parameters */
    private function sent(string $template): array
    {
        $sent = [];
        foreach ($this->outbox->queued as $mail) {
            if ($mail['template'] === $template) {
                $sent[] = [$mail['to'], $mail['template'], $mail['parameters']];
            }
        }

        return $sent;
    }

    public function testADomainGoesToTheCustomerWithTheConfirmedEmailAndOnlyThere(): void
    {
        $this->customer('c0000000000000000000000000000003', 'eve@example.ng', 'Chidi Obi', confirmed: false);
        $this->sync(['ada-shop.com' => 'Ada@Example.ng', 'chidi.com' => 'chidi@example.ng', 'eve.com' => 'eve@example.ng', 'none.com' => null]);
        // E-01: Chidi Obi has the name, not the email. E-02: Eve never confirmed hers.
        self::assertSame(['ada-shop.com' => self::ADA], $this->match());
        $mails = $this->sent(EmailTemplates::DOMAIN_LINKED);
        self::assertSame([1, 'ada@example.ng', 'matched'], [count($mails), $mails[0][0], $mails[0][2]['to']]);
        self::assertContains(AuditEventType::EXISTING_DOMAIN_MATCHED, $this->audit->types());
        // ED-3, E-09: neither the address nor its plain hash is kept with the domain, nor in the audit.
        $stored = json_encode([$this->rows('SELECT * FROM registrar_domains'), array_map(static fn ($e): array => $e->details, $this->audit->events)], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsStringIgnoringCase('ada@example.ng', $stored);
        self::assertStringNotContainsString(hash('sha256', 'ada@example.ng'), $stored);
        self::assertSame([], $this->rows("SELECT name FROM registrar_domains WHERE match_due_at IS NOT NULL"));
    }

    public function testACustomerWhoConfirmsLaterGetsTheirDomainAndSoDoesAChangedEmail(): void
    {
        $this->sync(['late.com' => 'late@example.ng', 'new-address.com' => 'ada.new@example.ng']);
        self::assertSame([], $this->match());
        $this->customer('c0000000000000000000000000000004', 'late@example.ng', 'Late');
        self::pdo()->prepare('UPDATE identities SET email = ?, email_lookup = ? WHERE email = ?')->execute(['ada.new@example.ng', hash('sha256', 'ada.new@example.ng'), 'ada@example.ng']);
        self::assertSame(['late.com' => 'c0000000000000000000000000000004', 'new-address.com' => self::ADA], $this->match());
    }

    public function testNothingIsLinkedWhileTheSwitchIsOffButStaffSeeWhatWouldMatch(): void
    {
        $this->on = false;
        $this->sync(['ada-shop.com' => 'ada@example.ng', 'other.com' => 'x@example.ng']);
        self::assertSame([], $this->match());
        self::assertSame([1, [true, false]], [$this->entries->counts()['matched'], array_column($this->entries->search('waiting', null, '', 10), 'matched')]);
        $this->on = true;
        self::assertSame(['ada-shop.com' => self::ADA], $this->match());
    }

    public function testSharedAndCompanyAddressesWaitForStaffAndAnEmptyListStopsEverything(): void
    {
        $this->customer('c0000000000000000000000000000005', 'info@paxofi.example', 'Paxofi');
        $this->shared->add('bob@example.ng', self::STAFF, $this->clock->now());
        $this->sync(['bought-by-us.com' => 'Info@Paxofi.example', 'designer.com' => 'bob@example.ng']);
        self::assertSame([], $this->match());

        $this->sync(['bought-by-us.com' => 'info@paxofi.example', 'designer.com' => 'bob@example.ng', 'ada-shop.com' => 'ada@example.ng']);
        $this->shared->remove('bob@example.ng');
        $this->shared->remove('@paxofi.example');
        self::assertSame([], $this->match());
    }

    public function testAnOwnerWithMoreThanTenDomainsWaitsForStaff(): void
    {
        $ten = [];
        for ($i = 1; $i <= 10; $i++) {
            $ten["shop{$i}.com"] = 'ada@example.ng';
        }
        $this->sync($ten + ['bob1.com' => 'bob@example.ng'] + ['shop11.com' => 'ada@example.ng']);
        self::assertSame(['bob1.com' => self::BOB], $this->match());
    }

    public function testNothingIsLinkedBeforeEveryOwnerWasRead(): void
    {
        $this->sync(['ada-shop.com' => 'ada@example.ng']);
        $this->lister->domains = ['ada-shop.com' => 'ada@example.ng', 'new.com' => 'ada@example.ng'];
        $this->entries->saveList($this->entries->sync('namecheap'), $this->lister->listDomains(), $this->clock->now()->modify('-12 hours'), $this->clock->now());
        self::assertSame([], $this->match());
        // One that can never be read holds up the rest for a day at most.
        $this->clock->advance('+25 hours');
        self::assertSame(['ada-shop.com' => self::ADA], $this->match());
    }

    public function testBothSidesAreReadAgainJustBefore(): void
    {
        $this->sync(['changed.com' => 'ada@example.ng', 'gone.com' => 'ada@example.ng', 'expired.com' => 'ada@example.ng', 'down.com' => 'ada@example.ng', 'slow.com' => 'ada@example.ng']);
        $this->lister->domains = ['changed.com' => 'someone@example.ng'] + (is_array($this->lister->domains) ? $this->lister->domains : []);
        $this->lister->ownerFailures['down.com'] = RegistrarListFailed::INCOMPLETE;
        $this->reader->answers = [
            'gone.com' => DomainReading::notAtRegistrar(),
            'expired.com' => DomainReading::found(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            'slow.com' => new \RuntimeException('timeout'),
        ];
        self::assertSame([], $this->match());
        // No answer is asked again in an hour; a plain no waits for the next reading.
        self::assertSame([['down.com'], ['slow.com']], $this->rows('SELECT name FROM registrar_domains WHERE match_due_at IS NOT NULL ORDER BY name'));
        $this->reader->answers = [];
        $this->lister->ownerFailures = [];
        $this->clock->advance('+61 minutes');
        self::assertSame(['down.com' => self::ADA, 'slow.com' => self::ADA], $this->match());
    }

    public function testStaffDecisionsComeFirst(): void
    {
        $this->sync(['pending.com' => 'ada@example.ng', 'taken-out.com' => 'ada@example.ng', 'hidden.com' => 'ada@example.ng']);
        $at = '2026-12-26 09:00:00';
        self::pdo()->exec("INSERT INTO domain_assignments (id, kind, registrar_domain_id, account_id, proof, state, proposed_by, proposed_at)
            SELECT REPEAT('1', 32), 'link', id, '" . self::BOB . "', 'Bank transfer seen', 'proposed', REPEAT('a', 32), '{$at}' FROM registrar_domains WHERE name = 'pending.com'");
        self::pdo()->exec("INSERT INTO domains (id, account_id, name, registrar, simulated, source, registered_at, expires_at) VALUES (REPEAT('9', 32), '" . self::BOB . "', 'taken-out.com', 'namecheap', 0, 'existing', '{$at}', '2027-05-01')");
        self::pdo()->exec("INSERT INTO domain_transfers_out (domain_id, account_id, checked_at, left_at) VALUES (REPEAT('9', 32), '" . self::BOB . "', '{$at}', '{$at}')");
        self::pdo()->exec("INSERT INTO domain_assignments (id, kind, registrar_domain_id, account_id, domain_id, proof, state, proposed_by, proposed_at, decided_by, decided_at, finished_at)
            SELECT REPEAT('2', 32), 'unlink', id, '" . self::BOB . "', REPEAT('9', 32), 'Wrong customer', 'done', REPEAT('a', 32), '{$at}', REPEAT('b', 32), '{$at}', '{$at}' FROM registrar_domains WHERE name = 'taken-out.com'");
        self::assertTrue($this->entries->hide((string) $this->rows("SELECT id FROM registrar_domains WHERE name = 'hidden.com'")[0][0], true, self::STAFF, $this->clock->now()));
        self::assertSame(['taken-out.com' => self::BOB], $this->match(), 'only the one that already left');
        $this->claim('hidden.com', self::ADA);
        $this->claim('taken-out.com', self::ADA);
        $this->work();
        self::assertSame([], $this->sent(EmailTemplates::DOMAIN_CLAIM_CODE));
    }

    public function testANewKeyReadsEveryOwnerAgainBeforeAnythingIsLinked(): void
    {
        $this->sync(['ada-shop.com' => 'ada@example.ng']);
        self::assertSame([], $this->match('k2'));
        $this->sync(['ada-shop.com' => 'ada@example.ng'], 'k2');
        self::assertSame(['ada-shop.com' => self::ADA], $this->match('k2'));
    }

    public function testACodeToTheOldEmailBringsTheDomainIntoTheAccount(): void
    {
        $this->on = false;
        $this->sync(['old-shop.com' => 'old@example.com']);
        $claim = $this->claim(' Old-Shop.com ');
        self::assertSame('not_found', $this->confirm($claim, '000000'), 'no code was sent yet');
        $this->work();
        $mails = $this->sent(EmailTemplates::DOMAIN_CLAIM_CODE);
        self::assertSame([1, 'old@example.com', 'old-shop.com'], [count($mails), $mails[0][0], $mails[0][2]['domain']]);
        $code = $mails[0][2]['code'];
        self::assertStringNotContainsString($code, json_encode($this->audit->events, JSON_THROW_ON_ERROR));
        self::assertSame(['not_found', 'not_found'], [$this->confirm($claim, $code === '111111' ? '222222' : '111111'), $this->confirm($claim, $code, self::ADA)]);
        self::assertSame(['accepted', 'not_found'], [$this->confirm($claim, substr($code, 0, 3) . ' ' . substr($code, 3)), $this->confirm($claim, $code)]);
        self::assertSame([], $this->held());
        $this->work();
        self::assertSame(['old-shop.com' => self::BOB], $this->held());
        self::assertSame([['bob@example.ng', 'claimed'], ['old@example.com', 'claimed_registrant']], array_map(static fn (array $m): array => [$m[0], $m[2]['to']], $this->sent(EmailTemplates::DOMAIN_LINKED)));
        self::assertContains(AuditEventType::EXISTING_DOMAIN_CLAIMED, $this->audit->types());
    }

    public function testEveryRequestLooksTheSameWhateverWeHold(): void
    {
        $this->sync(['held.com' => 'old@example.com', 'no-email.com' => null, 'ours.com' => 'info@paxofi.example']);
        $answers = [];
        foreach (['held.com', 'no-email.com', 'ours.com', 'unknown.com'] as $name) {
            $claim = $this->claim($name);
            $answers[] = [preg_match('/^[a-f0-9]{32}$/', $claim), $this->confirm($claim, '123456')];
        }
        self::assertSame(array_fill(0, 4, [1, 'not_found']), $answers);
        $this->work();
        self::assertSame(['old@example.com'], array_column($this->sent(EmailTemplates::DOMAIN_CLAIM_CODE), 0));
        self::assertSame([['held.com', 'sent', null], ['no-email.com', 'refused', 'owner_email_unusable'], ['ours.com', 'refused', 'owner_email_unusable'], ['unknown.com', 'refused', 'not_available']], $this->rows('SELECT name, state, last_code FROM domain_claims ORDER BY name'));
        foreach ([['domain' => 'not a name'], ['domain' => 'a.com', 'x' => 1], []] as $bad) {
            try {
                $this->claims->request('d' . substr(self::BOB, 1), self::BOB, AuditFixtures::client(), $bad);
                self::fail('accepted a malformed request');
            } catch (ExistingDomainRefused $e) {
                self::assertSame('invalid', $e->reason);
            }
        }
    }

    public function testACodeHasFiveTriesFifteenMinutesAndThreeADay(): void
    {
        $this->sync(['held.com' => 'old@example.com']);
        $tried = $this->claim('held.com');
        $late = $this->claim('held.com', self::ADA);
        $this->work();
        [$first, $second] = array_map(static fn (array $m): string => $m[2]['code'], $this->sent(EmailTemplates::DOMAIN_CLAIM_CODE));
        $wrong = $first === '000000' || $second === '000000' ? '999999' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->confirm($tried, $wrong);
        }
        self::assertSame(['not_found', 'not_found'], [$this->confirm($tried, $first), $this->confirm($tried, $second)], 'the sixth try is refused even with the right code');
        $this->clock->advance('+16 minutes');
        self::assertSame(['not_found', 'not_found'], [$this->confirm($late, $first, self::ADA), $this->confirm($late, $second, self::ADA)]);
        $this->claim('held.com');
        $this->claim('held.com');
        $this->work();
        self::assertCount(3, $this->sent(EmailTemplates::DOMAIN_CLAIM_CODE));
        self::assertSame([['held.com']], $this->rows("SELECT name FROM domain_claims WHERE last_code = 'too_many_codes'"));
        $this->clock->advance('+31 days');
        $this->work();
        self::assertSame([], $this->rows('SELECT id FROM domain_claims'));
    }

    public function testAnotherOwnerAfterTheCodeStopsTheClaim(): void
    {
        $this->sync(['held.com' => 'old@example.com']);
        $claim = $this->claim('held.com');
        $this->work();
        self::assertSame('accepted', $this->confirm($claim, $this->sent(EmailTemplates::DOMAIN_CLAIM_CODE)[0][2]['code']));
        $this->lister->domains = ['held.com' => 'someone.else@example.com'];
        $this->work();
        self::assertSame([[], [['failed', 'owner_changed']]], [$this->held(), $this->rows('SELECT state, last_code FROM domain_claims')]);
    }

    public function testOnATestSiteTheCodeGoesToTheCustomerWhoAsked(): void
    {
        $this->lister = new ScriptedDomainLister('namecheap');
        $this->reader = new ScriptedDomainReader('namecheap');
        $this->lister->domains = ['simulate.com' => 'made.up@example.test'];
        $this->entries->saveList($this->entries->sync('namecheap'), $this->lister->listDomains(), $this->clock->now(), $this->clock->now());
        $this->claim('simulate.com');
        $worker = new ExistingDomainClaimWorker($this->claimStore(), $this->shared, new ExistingDomainReads([$this->reader], [$this->lister], new RecordingCircuit(), 'staging'), $this->hash(), new CountingPasswordHasher(), $this->outbox, AuditFixtures::trail($this->audit), $this->clock);
        self::assertSame(1, $worker->runOnce());
        self::assertSame(['bob@example.ng'], array_column($this->sent(EmailTemplates::DOMAIN_CLAIM_CODE), 0));
    }
}
