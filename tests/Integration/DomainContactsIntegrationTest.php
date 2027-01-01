<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Domains\Contacts\ContactChangeRequestResult;
use PaxofiCloud\Application\Domains\Contacts\DomainContact;
use PaxofiCloud\Application\Domains\Contacts\DomainContactWorker;
use PaxofiCloud\Application\Domains\Contacts\NewContactChange;
use PaxofiCloud\Application\Identity\AccountOwner;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Database\RuntimeGrants;
use PaxofiCloud\Infrastructure\Domains\ContactVault;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAbuseHoldStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainContactStore;
use PaxofiCloud\Infrastructure\Domains\MysqlVerificationReminderStore;
use PaxofiCloud\Infrastructure\Identity\MysqlAccountOwners;
use PaxofiCloud\Infrastructure\Migrations\Migration;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;

/**
 * Migrations 0069 and 0095 and MysqlDomainContactStore on MySQL 8.4
 * (THREAT-MODEL-PROVISIONING.md §4.38, PV-322 to PV-327, PV-330, PV-336; §4.47).
 */
final class DomainContactsIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd4000000000000000000000000000001';
    private const string BOB = 'd4000000000000000000000000000002';
    private const string IDENTITY = 'e4000000000000000000000000000001';
    private const string STAFF_A = 'e4000000000000000000000000000002';
    private const string ORDER = 'c4000000000000000000000000000001';
    private const string DOMAIN = 'f4000000000000000000000000000001';
    private const string NG = 'f4000000000000000000000000000002';
    private const string REAL = 'f4000000000000000000000000000003';
    private const array AVAILABLE = ['namecheap:simulated'];

    private Repository $repository;
    private Migrator $migrator;
    private MysqlDomainContactStore $store;
    private MysqlVerificationReminderStore $reminders;
    private MysqlDomainAbuseHoldStore $holds;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        $this->repository = $repository;
        $this->migrator = new Migrator($connection, $repository, new MysqlAdvisoryLock($repository));
        $this->migrator->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->store = new MysqlDomainContactStore($connection, $repository, $transactions, ContactVault::fromProcessEnvironment());
        $this->reminders = new MysqlVerificationReminderStore($connection, $repository, $transactions, ContactVault::fromProcessEnvironment());
        $this->holds = new MysqlDomainAbuseHoldStore($connection, $repository, $transactions);
        $this->now = new \DateTimeImmutable('2026-12-21 09:00:00 UTC');
        $this->seed();
    }

    private function seed(): void
    {
        $pdo = self::pdo();
        foreach ([self::ALICE, self::BOB] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'T')")->execute([$account]);
        }
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'ada@example.ng', REPEAT('8', 64), 'Ada Obi', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::IDENTITY]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([self::ALICE, self::IDENTITY]);
        $pdo->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (?, 'PXO-2026-000001', ?, ?, 'fulfilled', 'NGN', 200, 0, 200, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', 'key-0000000000000001', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
            ->execute([self::ORDER, self::ALICE, self::IDENTITY]);
        $pdo->prepare("INSERT INTO invoices (id, number, account_id, order_id, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                bill_to_name, bill_to_line1, bill_to_city, bill_to_region, bill_to_postcode, bill_to_country, bill_to_phone, issued_at, due_at, expires_at, status_changed_at)
            VALUES (?, 'PXC-2026-000001', ?, ?, 'paid', 'NGN', 200, 0, 200, 'NG', 'VAT', 750, 'Ada Obi', '1 Street', 'Ikeja', 'Lagos', '100001', 'NG', '+2348000000000', NOW(6), NOW(6), NOW(6), NOW(6))")
            ->execute([self::ORDER, self::ALICE, self::ORDER]);
        foreach ([[self::DOMAIN, 1, 'contact-test.com', 1], [self::NG, 2, 'contact-test.com.ng', 1], [self::REAL, 3, 'real-test.com', 0]] as [$id, $line, $name, $simulated]) {
            $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
                VALUES (?, ?, 'domain_register', ?, 1, 100, 0, 100, 100, 'namecheap', 50, 'USD', REPEAT('f', 32))")->execute([self::ORDER, $line, $name]);
            $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                VALUES (?, ?, ?, ?, ?, 'namecheap', NULL, ?, '2026-11-01 09:00:00', '2027-11-01 09:00:00')")->execute([$id, self::ALICE, self::ORDER, $line, $name, $simulated]);
        }
    }

    /** @param array<string, string> $fields */
    private static function contact(array $fields = []): DomainContact
    {
        return DomainContact::fromInput($fields + [
            'full_name' => 'Ada Obi', 'email' => 'ada@example.ng', 'phone' => '+2348000000000',
            'address_line1' => '1 Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG',
        ]);
    }

    private function add(DomainContact $contact, string $domain = self::DOMAIN, string $account = self::ALICE): ContactChangeRequestResult
    {
        return $this->store->add(new NewContactChange($domain, $account, $contact, self::IDENTITY, $this->now, self::AVAILABLE), 3, 86400);
    }

    private function succeed(): void
    {
        $claimed = $this->store->claim($this->now, DomainContactWorker::LEASE_SECONDS);
        self::assertNotNull($claimed);
        self::assertTrue($this->store->finish($claimed, JobState::Succeeded, null, null, $this->now));
    }

    public function testTheInvoiceContactIsShownUntilAChangeSucceeds(): void
    {
        $state = $this->store->state(self::ALICE, self::DOMAIN);
        self::assertNotNull($state);
        self::assertTrue($state->fromInvoice, 'PV-17: never changed here');
        self::assertTrue(self::contact()->same($state->contact), 'the bill-to with the owner\'s address');
        self::assertNull($this->store->state(self::BOB, self::DOMAIN), 'PV-327: another account sees nothing');

        self::assertSame(ContactChangeRequestResult::UNCHANGED, $this->add(self::contact())->result);
        $added = $this->add(self::contact(['email' => 'new@example.org', 'city' => 'Lekki']));
        self::assertSame(ContactChangeRequestResult::ADDED, $added->result);
        self::assertTrue($added->emailChanged);
        self::assertSame(ContactChangeRequestResult::PENDING, $this->add(self::contact(['city' => 'Yaba']))->result);
        self::assertTrue($this->store->state(self::ALICE, self::DOMAIN)?->fromInvoice, 'still the invoice contact while the change is open');

        $claimed = $this->store->claim($this->now, DomainContactWorker::LEASE_SECONDS);
        self::assertSame(['new@example.org', 'Lekki', 'contact-test.com'], [$claimed?->contact?->email, $claimed?->contact?->city, $claimed?->domain]);
        self::assertNotNull($claimed);
        self::assertTrue($this->store->finish($claimed, JobState::Succeeded, null, null, $this->now));

        $state = $this->store->state(self::ALICE, self::DOMAIN);
        self::assertNotNull($state);
        self::assertFalse($state->fromInvoice);
        self::assertSame('new@example.org', $state->contact?->email);
        self::assertSame('succeeded', $state->change?->state->value);
    }

    public function testTheJobRowHoldsNoContact(): void
    {
        $this->add(self::contact(['email' => 'new@example.org']));
        $columns = self::pdo()->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'domain_contact_changes' ORDER BY ORDINAL_POSITION");
        self::assertNotFalse($columns);
        $names = array_map(static fn (mixed $n): string => is_string($n) ? $n : '', $columns->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([], array_intersect(['full_name', 'email', 'phone', 'address_line1', 'contact'], $names), 'PV-327');
        $row = self::pdo()->query('SELECT * FROM domain_contact_changes');
        self::assertNotFalse($row);
        self::assertStringNotContainsString('new@example.org', (string) json_encode($row->fetchAll(\PDO::FETCH_ASSOC)));
    }

    public function testNgNamesRealDomainsOnStagingAndHeldDomainsAreRefused(): void
    {
        self::assertSame(ContactChangeRequestResult::UNAVAILABLE, $this->add(self::contact(['city' => 'Yaba']), self::NG)->result, 'PV-329');
        self::assertSame(ContactChangeRequestResult::UNAVAILABLE, $this->add(self::contact(['city' => 'Yaba']), self::REAL)->result, 'PV-328');
        self::assertSame(ContactChangeRequestResult::NOT_FOUND, $this->add(self::contact(['city' => 'Yaba']), self::DOMAIN, self::BOB)->result);

        // PV-336: a hold stops a waiting change, and no new one is taken.
        $this->add(self::contact(['city' => 'Yaba']));
        $this->holds->place(self::DOMAIN, 'phishing', 'Report 1234', self::STAFF_A, $this->now);
        $code = self::pdo()->query('SELECT CONCAT(state, ":", last_code) FROM domain_contact_changes');
        self::assertNotFalse($code);
        self::assertSame('failed:abuse_hold', $code->fetchColumn());
        self::assertSame(ContactChangeRequestResult::SUSPENDED, $this->add(self::contact(['city' => 'Surulere']))->result);
        self::assertTrue($this->store->state(self::ALICE, self::DOMAIN)?->onHold);
    }

    public function testTheDailyLimitCountsEveryRequest(): void
    {
        foreach (['Yaba', 'Lekki', 'Ikoyi'] as $city) {
            self::assertSame(ContactChangeRequestResult::ADDED, $this->add(self::contact(['city' => $city]))->result);
            $claimed = $this->store->claim($this->now, DomainContactWorker::LEASE_SECONDS);
            self::assertNotNull($claimed);
            $this->store->finish($claimed, JobState::Failed, 'contacts_refused', null, $this->now);
        }
        $limited = $this->add(self::contact(['city' => 'Ajah']));
        self::assertSame(ContactChangeRequestResult::TOO_MANY, $limited->result);
        self::assertGreaterThan(86000, $limited->retryAfter);
    }

    /** PV-390: a copy of the database shows nothing of the contact, and refuses one that is not sealed. */
    public function testTheContactIsStoredSealed(): void
    {
        $this->add(self::contact(['email' => 'new@example.org', 'company' => 'Obi & Sons']));
        $rows = self::pdo()->query('SELECT * FROM domain_registrant_contacts');
        self::assertNotFalse($rows);
        $row = $rows->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame(['change_id', 'domain_id', 'account_id', 'sealed', 'created_at'], array_keys($row));
        $stored = (string) json_encode($row);
        // Whole values only: random ids (hex) and the sealed text (base64url)
        // can contain a short piece such as "2348" or "Obi" by chance.
        foreach (['new@example.org', 'Ada Obi', 'Obi & Sons', '+2348000000000', '2348000000000', 'Ikeja', '1 Street'] as $clear) {
            self::assertStringNotContainsString($clear, $stored);
        }
        self::assertStringStartsWith('v1.t1.', is_string($row['sealed']) ? $row['sealed'] : '');

        $insert = self::pdo()->prepare('UPDATE domain_registrant_contacts SET sealed = ?');
        foreach (['', 'new@example.org', str_repeat('Ada Obi ', 30), 'v1.t1.short'] as $bad) {
            try {
                $insert->execute([$bad]);
                self::fail('The database took ' . $bad);
            } catch (\PDOException $e) {
                self::assertStringContainsString('chk_domain_registrant_contacts_sealed', $e->getMessage());
            }
        }
    }

    /** PV-391: a contact that does not open is never replaced by the invoice contact, and its change goes to staff. */
    public function testAContactThatDoesNotOpenIsNeverGuessed(): void
    {
        $this->add(self::contact(['email' => 'new@example.org']));
        $this->succeed();
        // Later, so that which change is the latest does not depend on the random IDs.
        $this->now = $this->now->modify('+1 minute');
        $this->add(self::contact(['email' => 'later@example.org']));
        $sealed = self::pdo()->query("SELECT rc.sealed FROM domain_registrant_contacts rc JOIN domain_contact_changes c ON c.id = rc.change_id WHERE c.state = 'succeeded'");
        self::assertNotFalse($sealed);
        self::pdo()->prepare("UPDATE domain_registrant_contacts rc JOIN domain_contact_changes c ON c.id = rc.change_id SET rc.sealed = ? WHERE c.state = 'queued'")->execute([$sealed->fetchColumn()]);
        $claimed = $this->store->claim($this->now, DomainContactWorker::LEASE_SECONDS);
        self::assertNotNull($claimed);
        self::assertNull($claimed->contact, 'copied from another change');
        self::assertTrue($this->store->finish($claimed, JobState::Succeeded, null, null, $this->now));

        $state = $this->store->state(self::ALICE, self::DOMAIN);
        self::assertNotNull($state);
        self::assertNull($state->contact);
        self::assertFalse($state->fromInvoice);
        $due = $this->reminders->due($this->now->modify('+2 days'), 100);
        self::assertSame(['ada@example.ng', null, ''], [$due[0]->ownerEmail ?? null, $due[0]->registrantEmail ?? null, $due[0]->registrantName ?? null]);
    }

    /** PV-392: a simulated row in clear goes and its open change closes; a real one stops the migration. */
    public function testTheMigrationRemovesSimulatedContactsAndStopsAtARealOne(): void
    {
        self::emptyDatabase();
        $all = (new MigrationLoader())->load(self::basePath() . '/migrations');
        $before = array_values(array_filter($all, static fn (Migration $m): bool => $m->version < '0095'));
        self::assertCount(94, $before);
        $this->migrator->migrate($before);
        $this->seed();
        $pdo = self::pdo();
        foreach ([[self::DOMAIN, 'a'], [self::REAL, 'b']] as [$domain, $id]) {
            $pdo->prepare("INSERT INTO domain_contact_changes (id, domain_id, account_id, actor_id, email_changed, requested_at, state, attempts, next_attempt_at, state_changed_at)
                VALUES (REPEAT(?, 32), ?, ?, ?, 1, NOW(6), 'queued', 0, NOW(6), NOW(6))")->execute([$id, $domain, self::ALICE, self::IDENTITY]);
            $pdo->prepare("INSERT INTO domain_registrant_contacts (change_id, domain_id, account_id, full_name, email, phone, address_line1, city, region, postcode, country, created_at)
                VALUES (REPEAT(?, 32), ?, ?, 'Ada', 'a@example.ng', '+2348000000000', '1 Street', 'Ikeja', 'Lagos', '100001', 'NG', NOW(6))")->execute([$id, $domain, self::ALICE]);
        }
        try {
            $this->migrator->migrate($all);
            self::fail('A real contact was dropped.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('0095', $e->getMessage());
        }
        $kept = $pdo->query('SELECT GROUP_CONCAT(full_name, domain_id) FROM domain_registrant_contacts');
        self::assertNotFalse($kept);
        self::assertSame('Ada' . self::REAL, $kept->fetchColumn(), 'the real contact is still there, whole');

        $pdo->exec('DELETE FROM domain_registrant_contacts');
        $this->migrator->migrate($all);
        $state = $this->store->state(self::ALICE, self::DOMAIN);
        self::assertTrue($state?->fromInvoice);
        self::assertSame(['failed', 'contact_removed'], [$state->change?->state->value, $state->change?->code]);
        self::assertSame(ContactChangeRequestResult::ADDED, $this->add(self::contact(['city' => 'Yaba']))->result);
    }

    /** PV-387: the oldest active owner. */
    public function testTheAccountOwnerIsFound(): void
    {
        $owners = new MysqlAccountOwners($this->repository);
        self::assertEquals(new AccountOwner(self::IDENTITY, 'ada@example.ng'), $owners->ownerOf(self::ALICE));
        self::assertNull($owners->ownerOf(self::BOB));
        self::pdo()->exec("UPDATE account_members SET role = 'admin'");
        self::assertNull($owners->ownerOf(self::ALICE));
    }

    /** PV-330: a change that gave a new address restarts the 15 days and reminds that address too. */
    public function testANewAddressRestartsTheVerificationReminders(): void
    {
        self::assertSame([], $this->reminders->due($this->now, 100), 'registered 50 days ago: past its window');
        $this->now = new \DateTimeImmutable('2026-12-19 09:00:00 UTC');
        $this->add(self::contact(['email' => 'new@example.org']));
        $this->succeed();

        $this->now = new \DateTimeImmutable('2026-12-21 09:00:00 UTC');
        $due = $this->reminders->due($this->now, 100);
        self::assertCount(1, $due);
        self::assertSame(['contact-test.com', '2026-12-19 09:00:00', 'ada@example.ng', 'new@example.org', 'Ada Obi'], [
            $due[0]->name, $due[0]->startedAt->format('Y-m-d H:i:s'), $due[0]->ownerEmail, $due[0]->registrantEmail, $due[0]->registrantName,
        ]);
        self::assertTrue($this->reminders->record($due[0], 'd1', $this->now, null));
        self::assertSame([], $this->reminders->due($this->now, 100));

        // A later change that keeps the address restarts nothing.
        $this->add(self::contact(['email' => 'new@example.org', 'city' => 'Lekki']));
        $this->now = new \DateTimeImmutable('2026-12-21 10:00:00 UTC');
        $this->succeed();
        self::assertSame([], $this->reminders->due(new \DateTimeImmutable('2026-12-22 11:00:00 UTC'), 100));
    }

    public function testTheRuntimeUserCannotChangeAContactOrTheWhoOfAChange(): void
    {
        self::assertSame(['SELECT', 'INSERT'], RuntimeGrants::POLICY['domain_registrant_contacts']);
        self::assertSame(['SELECT', 'INSERT', 'UPDATE (state, attempts, next_attempt_at, lease_token, lease_expires_at, last_code, state_changed_at)'], RuntimeGrants::POLICY['domain_contact_changes']);
    }
}
