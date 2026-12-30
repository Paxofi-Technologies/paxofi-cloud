<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PaxofiCloud\Application\Domains\Existing\OwnerEmailHash;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAbuseHoldStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAssignmentStore;
use PaxofiCloud\Application\Domains\Abuse\AbuseHoldResult;
use PaxofiCloud\Infrastructure\Database\GrantsRefused;
use PaxofiCloud\Application\Provisioning\Registration\RegisteredDomain;
use PaxofiCloud\Infrastructure\Database\RuntimeGrants;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainClaimStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainMatchStore;
use PaxofiCloud\Infrastructure\Domains\MysqlSharedEmailStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlRegistrationStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlRenewalStore;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferredDomain;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainTransfersIn;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainLocks;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutStatus;
use PaxofiCloud\Application\Provisioning\Renewal\RenewedDomain;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use Paxofi\Core\Persistence\PdoConnection;
use Paxofi\Core\Persistence\PdoRepository;
use Paxofi\Core\Persistence\TransactionManager;
use PaxofiCloud\Application\Domains\Privacy\NewPrivacyChange;
use PaxofiCloud\Application\Domains\Privacy\PrivacyRequestResult;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Application\Domains\NameServers\NameServerRequestResult;
use PaxofiCloud\Application\Domains\NameServers\NewNameServerChange;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainNameServerStore;
use PaxofiCloud\Application\Domains\Dns\DnsEdit;
use PaxofiCloud\Application\Domains\Dns\DnsEditResult;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Infrastructure\Domains\MysqlDnsZoneStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingSalesStore;
use PaxofiCloud\Infrastructure\Operations\MysqlSwitchStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainSyncStore;
use PaxofiCloud\Application\Domains\Sync\RegistryRead;
use PaxofiCloud\Application\Domains\Sync\SyncDomain;
use PDO;
use PDOException;

/**
 * §6.22 / D-14: the runtime MySQL user cannot change or delete audit events,
 * cannot read migration bookkeeping and cannot run DDL. Needs DB_ROOT_PASSWORD
 * (test-only) to create the throwaway runtime user, as the MySQL init script
 * does on a real host.
 */
final class RuntimeGrantsIntegrationTest extends IntegrationTestCase
{
    private const string USER = 'pc_itest_app';
    private const string PASSWORD = 'itest-runtime-only';

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $root = self::root();
        $root->exec("DROP USER IF EXISTS '" . self::USER . "'@'%'");
        $root->exec("CREATE USER '" . self::USER . "'@'%' IDENTIFIED BY '" . self::PASSWORD . "'");
        // The init script gives the owner GRANT OPTION on its own schema only.
        $root->exec("GRANT ALL PRIVILEGES ON `paxoficloud`.* TO '" . self::env('DB_USERNAME') . "'@'%' WITH GRANT OPTION");
        [$connection, $repository] = self::owner();
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
    }

    protected function tearDown(): void
    {
        if (getenv('PAXOFICLOUD_INTEGRATION') === '1') {
            self::root()->exec("DROP USER IF EXISTS '" . self::USER . "'@'%'");
            self::pdo()->exec('DROP TABLE IF EXISTS pc_itest_unlisted');
        }
        parent::tearDown();
    }

    public function testTheRuntimeUserCanAppendButNeverRewriteTheAuditLog(): void
    {
        [$connection, $repository] = self::owner();
        $result = (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::assertSame(count(RuntimeGrants::POLICY), $result['tables']);

        $app = self::runtime();
        $app->exec("INSERT INTO audit_events (seq, id, occurred_at, event_type, outcome, request_id, details, prev_hash, hash)
                    VALUES (1, REPEAT('a', 32), NOW(6), 'test.event', 'success', 'req-1', '{}', REPEAT('0', 64), REPEAT('1', 64))");
        self::assertEquals(1, self::scalar($app, 'SELECT COUNT(*) FROM audit_events'));
        $app->exec("UPDATE audit_chain_head SET seq = 1, hash = REPEAT('1', 64) WHERE id = 1");

        self::assertDenied($app, "UPDATE audit_events SET outcome = 'failure' WHERE seq = 1");
        self::assertDenied($app, 'DELETE FROM audit_events WHERE seq = 1');
        self::assertDenied($app, 'DELETE FROM audit_chain_head WHERE id = 1');
        self::assertDenied($app, 'SELECT * FROM schema_migrations');
        self::assertDenied($app, 'CREATE TABLE pc_itest_runtime_ddl (id INT)');
        self::assertDenied($app, 'DROP TABLE identities');
        self::assertSame('test.event', self::scalar(self::pdo(), 'SELECT event_type FROM audit_events WHERE seq = 1'), 'the event is unchanged');

        // The retired Spaceship price check's tables are gone (SP-12, migration 0049).
        self::assertEquals(0, self::scalar(self::pdo(), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'spaceship\\_price\\_check%'"));

        // Registrar API checks are append-only too (GO-10).
        $app->exec("INSERT INTO registrar_api_checks (id, provider, trigger_kind, checked_at, outcome, reason) VALUES (REPEAT('c', 32), 'go54', 'cli', NOW(6), 'done', NULL)");
        $app->exec("INSERT INTO registrar_api_check_items (check_id, seq, operation, http_status, outcome, content_kind, body_bytes, shape) VALUES (REPEAT('c', 32), 0, 'version', 200, 'ok', 'json', 1, 'string')");
        self::assertDenied($app, "UPDATE registrar_api_check_items SET shape = 'number' WHERE check_id = REPEAT('c', 32)");
        self::assertDenied($app, "DELETE FROM registrar_api_check_items WHERE check_id = REPEAT('c', 32)");
        self::assertDenied($app, "DELETE FROM registrar_api_checks WHERE id = REPEAT('c', 32)");

        // Orders and invoices (CD-24, C-44): status may move; totals and lines never change.
        $app->exec("INSERT INTO accounts (id, type, name) VALUES (REPEAT('d', 32), 'personal', 'T')");
        $app->exec("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
                    VALUES (REPEAT('e', 32), 'g@example.test', REPEAT('9', 64), 'G', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))");
        $app->exec("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                        billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
                    VALUES (REPEAT('o', 32), 'PXO-2026-000001', REPEAT('d', 32), REPEAT('e', 32), 'pending_payment', 'NGN', 100, 0, 100, 'NG', 'VAT', 750,
                        'NG', NULL, 0, 'v1', 'key-0000000000000001', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))");
        $app->exec("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
                    VALUES (REPEAT('o', 32), 1, 'domain_register', 'grants-test.com', 1, 100, 0, 100, 100, 'domainnameapi', 50, 'USD', REPEAT('f', 32))");
        $app->exec("UPDATE orders SET status = 'cancelled', status_changed_at = NOW(6) WHERE id = REPEAT('o', 32)");
        self::assertDenied($app, "UPDATE orders SET total_minor = 1, subtotal_minor = 1 WHERE id = REPEAT('o', 32)");
        self::assertDenied($app, "UPDATE orders SET account_id = REPEAT('d', 32) WHERE id = REPEAT('o', 32)");
        self::assertDenied($app, "DELETE FROM orders WHERE id = REPEAT('o', 32)");
        self::assertDenied($app, "UPDATE order_lines SET price_minor = 1 WHERE order_id = REPEAT('o', 32)");
        self::assertDenied($app, "DELETE FROM order_lines WHERE order_id = REPEAT('o', 32)");
        self::assertDenied($app, 'UPDATE invoices SET total_minor = 1');
        self::assertDenied($app, 'DELETE FROM invoice_lines');
        self::assertDenied($app, "UPDATE tax_rates SET rate_bp = 0 WHERE country = 'NG'");
        // The tax editor adds rows (CD-28); history can never be rewritten or removed.
        $app->exec("INSERT INTO tax_rates (country, tax_name, rate_bp, effective_from, created_by) VALUES ('NG', 'VAT', 800, '2099-01-01 00:00:00', 'grants-test')");
        self::assertDenied($app, "DELETE FROM tax_rates WHERE created_by = 'grants-test'");

        // The ledger is append-only (PY-13, LED-002): entries and lines are written once; the chart of accounts is read-only.
        $app->exec("INSERT INTO journal_entries (id, source_key, kind, currency, posted_at) VALUES (REPEAT('a', 32), 'payment:grants-test', 'payment', 'NGN', NOW(6))");
        $app->exec("INSERT INTO journal_lines (entry_id, line_no, account_code, customer_account_id, debit_minor, credit_minor)
                    VALUES (REPEAT('a', 32), 1, 'clearing_paystack', NULL, 100, 0), (REPEAT('a', 32), 2, 'receivable', REPEAT('d', 32), 0, 100)");
        self::assertDenied($app, "UPDATE journal_lines SET debit_minor = 1 WHERE entry_id = REPEAT('a', 32)");
        self::assertDenied($app, "DELETE FROM journal_lines WHERE entry_id = REPEAT('a', 32)");
        self::assertDenied($app, "UPDATE journal_entries SET currency = 'USD' WHERE id = REPEAT('a', 32)");
        self::assertDenied($app, "DELETE FROM journal_entries WHERE id = REPEAT('a', 32)");
        self::assertDenied($app, "INSERT INTO ledger_accounts (code, name, normal_side, per_customer) VALUES ('owner_drawings', 'X', 'debit', 0)");
        self::assertDenied($app, "UPDATE ledger_accounts SET normal_side = 'credit' WHERE code = 'receivable'");

        // Payment attempts (PY-5, PY-9): state and settlement columns move; amount, currency, reference and invoice never change.
        $app->exec("INSERT INTO invoices (id, number, account_id, order_id, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                        bill_to_name, bill_to_line1, bill_to_city, bill_to_region, bill_to_country, bill_to_phone, issued_at, due_at, expires_at, status_changed_at)
                    VALUES (REPEAT('i', 32), 'PXC-2026-000001', REPEAT('d', 32), REPEAT('o', 32), 'unpaid', 'NGN', 100, 0, 100, 'NG', 'VAT', 750,
                        'G', '1 Test Street', 'Ikeja', 'Lagos', 'NG', '+2348000000000', NOW(6), NOW(6), NOW(6), NOW(6))");
        $app->exec("INSERT INTO payment_attempts (id, reference, account_id, invoice_id, initiated_by, gateway, state, amount_minor, currency, idempotency_key, request_hash, created_at, state_changed_at)
                    VALUES (REPEAT('p', 32), 'PXC-01JBTEST0000000000000000AB', REPEAT('d', 32), REPEAT('i', 32), REPEAT('e', 32), 'paystack', 'initiated', 100, 'NGN',
                        'pay-key-0000000000001', REPEAT('h', 64), NOW(6), NOW(6))");
        $app->exec("UPDATE payment_attempts SET claimed_at = NOW(6) WHERE id = REPEAT('p', 32) AND state = 'initiated'");
        $app->exec("UPDATE payment_attempts SET state = 'pending', checkout_url = 'https://checkout.paystack.com/x', next_check_at = NOW(6), state_changed_at = NOW(6) WHERE id = REPEAT('p', 32)");
        $app->exec("UPDATE payment_attempts SET checks = checks + 1, next_check_at = NOW(6) WHERE id = REPEAT('p', 32) AND checks = 0");
        $app->exec("UPDATE payment_attempts SET state = 'succeeded', gateway_transaction_id = '4099260516', paid_minor = 100, paid_currency = 'NGN', fee_minor = 2,
                        paid_at = NOW(6), next_check_at = NULL, state_changed_at = NOW(6) WHERE id = REPEAT('p', 32) AND state IN ('initiated', 'pending', 'unknown')");
        $app->exec("UPDATE invoices SET status = 'paid', status_changed_at = NOW(6) WHERE id = REPEAT('i', 32) AND status = 'unpaid'");
        self::assertDenied($app, "UPDATE payment_attempts SET amount_minor = 1 WHERE id = REPEAT('p', 32)");
        self::assertDenied($app, "UPDATE payment_attempts SET currency = 'USD' WHERE id = REPEAT('p', 32)");
        self::assertDenied($app, "UPDATE payment_attempts SET invoice_id = REPEAT('j', 32) WHERE id = REPEAT('p', 32)");
        self::assertDenied($app, "UPDATE payment_attempts SET reference = 'PXC-01JBTEST0000000000000000AC' WHERE id = REPEAT('p', 32)");
        self::assertDenied($app, "DELETE FROM payment_attempts WHERE id = REPEAT('p', 32)");

        // Gateway webhook events (PY-7): written once, never edited or removed.
        $app->exec("INSERT INTO gateway_events (id, gateway, event_key, event, reference, payload_sha256, received_at)
                    VALUES (REPEAT('g', 32), 'paystack', REPEAT('a', 64), 'charge.success', 'PXC-01JBTEST0000000000000000AB', REPEAT('b', 64), NOW(6))");
        self::assertDenied($app, "UPDATE gateway_events SET event = 'charge.failed' WHERE id = REPEAT('g', 32)");
        self::assertDenied($app, "DELETE FROM gateway_events WHERE id = REPEAT('g', 32)");

        // Gateway keys (PY-3): saved and re-encrypted, never deleted by the app.
        $app->exec("INSERT INTO payment_gateway_credentials (id, provider, environment, access_level, envelope, key_id, review_due_on) VALUES ('paystack-dev', 'paystack', 'dev', 'read-write', 'x', 'k1', '2027-01-01')");
        $app->exec("UPDATE payment_gateway_credentials SET envelope = 'y' WHERE id = 'paystack-dev'");
        self::assertDenied($app, "DELETE FROM payment_gateway_credentials WHERE id = 'paystack-dev'");
        $app->exec("INSERT INTO payment_webhook_secrets (id, provider, environment, access_level, envelope, key_id, review_due_on) VALUES ('paystack-dev', 'paystack', 'dev', 'read-write', 'x', 'k1', '2027-01-01')");
        $app->exec("UPDATE payment_webhook_secrets SET envelope = 'y' WHERE id = 'paystack-dev'");
        self::assertDenied($app, "DELETE FROM payment_webhook_secrets WHERE id = 'paystack-dev'");

        // Ordinary tables keep full row access.
        self::scalar($app, 'SELECT COUNT(*) FROM identities');
        $app->exec("DELETE FROM email_outbox WHERE id = 'none'");

        // Delivery reports (E-15, E-16): never deleted on their own; the retention job removes them with their outbox row.
        $app->exec("INSERT INTO email_outbox (id, template, recipient_hash, payload, status, next_attempt_at, provider, sent_at)
                    VALUES (REPEAT('m', 32), 'verify-email', REPEAT('a', 64), NULL, 'sent', NOW(6), 'brevo', NOW(6))");
        $app->exec("INSERT INTO email_delivery_events (outbox_id, provider, outcome, occurred_at, received_at, dedupe_key)
                    VALUES (REPEAT('m', 32), 'brevo', 'delivered', NOW(6), NOW(6), REPEAT('c', 64))");
        self::assertDenied($app, "DELETE FROM email_delivery_events WHERE outbox_id = REPEAT('m', 32)");
        self::assertDenied($app, "UPDATE email_delivery_events SET outcome = 'hard_bounce' WHERE outbox_id = REPEAT('m', 32)");
        $app->exec("DELETE FROM email_outbox WHERE id = REPEAT('m', 32) AND status = 'sent'");
        self::assertEquals(0, self::scalar($app, 'SELECT COUNT(*) FROM email_delivery_events'));
    }

    public function testTheRuntimeUserRecordsARegisteredDomainOnce(): void
    {
        // Provisioning PV-23, PV-T43: the store's own statement, run as the runtime user (SELECT and INSERT on domains only).
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::seedOrderLine();

        $app = self::runtime();
        $store = new MysqlRegistrationStore(new PdoConnection($app), new PdoRepository($app));
        $at = new \DateTimeImmutable('2026-12-12 10:00:00 UTC');
        $domain = static fn (): RegisteredDomain => new RegisteredDomain(bin2hex(random_bytes(16)), str_repeat('d', 32), str_repeat('o', 32), 1, 'grants-test.com', 'domainnameapi', 'sim-ref-1', true, $at, $at->modify('+1 year'), ['ns1.paxofi.cloud', 'ns2.paxofi.cloud', 'ns3.paxofi.cloud']);
        $store->record($domain());
        $store->record($domain());
        self::assertSame('system ns1.paxofi.cloud,ns2.paxofi.cloud,ns3.paxofi.cloud queued', self::scalar($app, "SELECT GROUP_CONCAT(CONCAT_WS(' ', actor_id, nameservers, state)) FROM domain_nameserver_changes"));
        self::assertEquals(1, self::scalar($app, 'SELECT COUNT(*) FROM domains'), 'a second record of the same line is a no-op');
        self::assertDenied($app, "UPDATE domains SET name = 'other.com'");
        self::assertDenied($app, 'DELETE FROM domains');
    }

    public function testTheRuntimeUserRecordsAFailoverMoveButNeverRewritesOrRemovesIt(): void
    {
        // Provisioning PV-318: the store's own statements, as the runtime user (SELECT and INSERT on registration_failovers only).
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::seedOrderLine();

        $app = self::runtime();
        $store = new MysqlRegistrationStore(new PdoConnection($app), new PdoRepository($app));
        $at = new \DateTimeImmutable('2026-12-21 09:00:00 UTC');
        self::assertTrue($store->recordFailover(str_repeat('o', 32), 1, 'domainnameapi', 'namecheap', 60, $at));
        self::assertFalse($store->recordFailover(str_repeat('o', 32), 1, 'domainnameapi', 'dynadot', 60, $at));
        self::assertSame(['domainnameapi'], $store->failedOverFrom(str_repeat('o', 32), 1));
        self::assertDenied($app, "UPDATE registration_failovers SET to_registrar = 'dynadot'");
        self::assertDenied($app, 'DELETE FROM registration_failovers');
        self::assertDenied($app, "UPDATE order_lines SET registrar = 'dynadot'");
    }

    public function testTheRuntimeUserKeepsOneRegistryReadPerDomainButNeverDeletesOrMovesIt(): void
    {
        // Provisioning PV-303, PV-304: the store's own statements, as the runtime user.
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::seedOrderLine();
        $owner = self::pdo();
        $owner->exec("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                    VALUES (REPEAT('a', 32), REPEAT('d', 32), REPEAT('o', 32), 1, 'grants-test.com', 'domainnameapi', NULL, 1, '2026-12-12 10:00:00', '2027-12-12 10:00:00')");

        $app = self::runtime();
        $store = new MysqlDomainSyncStore(new PdoConnection($app), new PdoRepository($app));
        $now = new \DateTimeImmutable('2026-12-21 09:00:00 UTC');

        self::assertSame([], self::syncDue($store, $now, 'real:domainnameapi'), 'a simulated domain is read only by the simulator');
        $domains = self::syncDue($store, $now, 'simulated:domainnameapi');
        self::assertCount(1, $domains);
        self::assertSame(['grants-test.com', 'domainnameapi', true, '2027-12-12', null], [$domains[0]->name, $domains[0]->registrar, $domains[0]->simulated, $domains[0]->expiresAt->format('Y-m-d'), $domains[0]->last]);

        $store->save(new RegistryRead(str_repeat('a', 32), $now, 'not_at_registrar', null, $now, null, null, null, null));
        self::assertSame([], self::syncDue($store, $now, 'simulated:domainnameapi'), 'read in the last 24 hours');
        $store->save(new RegistryRead(str_repeat('a', 32), $now->modify('-25 hours'), 'found', new \DateTimeImmutable('2028-01-30'), null, null, new \DateTimeImmutable('2028-01-30'), null, null));
        $last = self::syncDue($store, $now, 'simulated:domainnameapi')[0]->last ?? null;
        self::assertNotNull($last);
        self::assertSame(['found', '2028-01-30', '2028-01-30', null], [$last->code, $last->registryExpiry?->format('Y-m-d'), $last->differsExpiry?->format('Y-m-d'), $last->missingSince]);
        self::assertEquals(1, self::scalar($app, 'SELECT COUNT(*) FROM domain_registry_reads'), 'one row per domain');

        self::assertTrue(self::syncDue($store, $now, 'simulated:domainnameapi')[0]->wantsVerification ?? false, 'PV-331: nothing confirmed yet');
        $store->save(new RegistryRead(str_repeat('a', 32), $now->modify('-25 hours'), 'found', null, null, null, null, null, null, $now->modify('-25 hours'), true, $now->modify('-3 days')));
        $last = self::syncDue($store, $now, 'simulated:domainnameapi')[0] ?? null;
        self::assertNotNull($last);
        self::assertSame([false, true, '2026-12-18'], [$last->wantsVerification, $last->last?->verified, $last->last?->verifiedAt?->format('Y-m-d')], 'confirmed since it was registered');
        try {
            $app->exec("UPDATE domain_registry_reads SET verified = 0 WHERE domain_id = REPEAT('a', 32)");
            self::fail('An unconfirmed registrant was kept with a confirmation date.');
        } catch (PDOException $e) {
            self::assertSame(3819, $e->errorInfo[1] ?? null, 'the table refuses it');
        }

        // Gone: read again only after a week.
        $store->save(new RegistryRead(str_repeat('a', 32), $now->modify('-2 days'), 'not_at_registrar', null, $now->modify('-3 days'), $now->modify('-2 days'), null, null, null));
        self::assertSame([], self::syncDue($store, $now, 'simulated:domainnameapi'));

        self::assertDenied($app, 'DELETE FROM domain_registry_reads');
        self::assertDenied($app, "UPDATE domain_registry_reads SET domain_id = REPEAT('b', 32)");
        self::assertDenied($app, "UPDATE domains SET expires_at = '2030-01-01'");
    }

    public function testTheRuntimeUserAssignsAnExistingDomainAndTakesItOutButNeverRewritesIt(): void
    {
        // THREAT-MODEL-EXISTING-DOMAINS.md ED-11, ED-18, ED-22: the store's own statements, as the runtime user.
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::pdo()->exec("INSERT INTO accounts (id, type, name) VALUES (REPEAT('d', 32), 'personal', 'T')");
        self::pdo()->exec("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (REPEAT('e', 32), 'g@example.test', REPEAT('9', 64), 'G', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))");
        self::pdo()->exec("INSERT INTO account_members (account_id, identity_id, role) VALUES (REPEAT('d', 32), REPEAT('e', 32), 'owner')");

        $app = self::runtime();
        $runtime = new PdoConnection($app);
        $repository = new PdoRepository($app);
        $transactions = new TransactionManager($runtime);
        $store = new MysqlDomainAssignmentStore($runtime, $repository, $transactions);
        $now = new \DateTimeImmutable('2026-12-26 09:00:00 UTC');
        $expiry = $now->modify('+200 days');
        [$one, $two, $account] = [str_repeat('1', 32), str_repeat('2', 32), str_repeat('d', 32)];
        self::assertTrue($store->requestCheck('go54', 'old.com.ng', $one, $now));
        $store->saveCheck('go54', 'old.com.ng', 'found', $expiry, $now);
        $entry = self::scalar($app, 'SELECT id FROM registrar_domains');
        self::assertIsString($entry);
        $emails = static function (): void {
        };
        $proposal = $store->propose('link', $entry, $account, 'Proof seen by staff', $one, $now);
        self::assertSame('done', $store->decide((string) $proposal->proposalId, true, $two, $now, $emails)->result);
        $due = $store->dueLink(['go54'], $now);
        self::assertNotNull($due);
        $store->linkNotDone($due, 'registrar_error', $now, $now);
        self::assertSame('done', $store->link($due, $expiry, true, $now, $emails)->result);
        self::assertDenied($app, "UPDATE domains SET account_id = REPEAT('x', 32)");
        self::assertDenied($app, "UPDATE domain_assignments SET proof = 'other'");
        self::assertDenied($app, "UPDATE domain_assignments SET proposed_by = REPEAT('x', 32)");
        self::assertDenied($app, 'DELETE FROM domain_assignments');

        // ED-8 to ED-10: matching, the shared emails and a customer's claim.
        $matches = new MysqlDomainMatchStore($runtime, $repository, $transactions);
        $matches->compareNewEmails(new OwnerEmailHash('k', str_repeat('k', 32)), 10, $now);
        $shared = new MysqlSharedEmailStore($runtime, $repository);
        self::assertSame([true, true], [$shared->add('@example.com', $one, $now), $shared->remove('@example.com')]);
        self::assertDenied($app, "UPDATE domain_shared_emails SET address = 'x@example.com'");
        $store->saveCheck('namecheap', 'claimed.com', 'found', $expiry, $now);
        $store->requestCheck('namecheap', 'claimed.com', $one, $now);
        $store->saveCheck('namecheap', 'claimed.com', 'found', $expiry, $now);
        $claims = new MysqlDomainClaimStore($runtime, $repository, $transactions);
        $claims->add(str_repeat('c', 32), $account, 'claimed.com', $now);
        $claim = $claims->due([], $now);
        self::assertNotNull($claim);
        $claims->codeSent($claim, str_repeat('0', 64), 'hash', $now, static function (): void {
        });
        self::assertTrue($claims->confirm($account, $claim->id, static fn (?string $hash): bool => $hash === 'hash', 5, $now->modify('-1 hour'), $now));
        self::assertDenied($app, "UPDATE domain_claims SET account_id = REPEAT('x', 32)");
        $claims->forget($now->modify('+1 day'));

        $out = $store->propose('unlink', $entry, null, 'Wrong customer', $two, $now);
        self::assertSame('done', $store->decide((string) $out->proposalId, true, $one, $now, $emails)->result);
        self::assertSame(0, $store->countAssigned());
    }

    public function testTheRuntimeUserPlacesAndLiftsAnAbuseHoldButNeverRewritesOrRemovesIt(): void
    {
        // Provisioning PV-336 to PV-338: the store's own statements, as the runtime user.
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::seedOrderLine();
        self::pdo()->exec("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                    VALUES (REPEAT('a', 32), REPEAT('d', 32), REPEAT('o', 32), 1, 'grants-test.com', 'domainnameapi', NULL, 1, '2026-12-12 10:00:00', '2027-12-12 10:00:00')");

        $app = self::runtime();
        $runtime = new PdoConnection($app);
        $store = new MysqlDomainAbuseHoldStore($runtime, new PdoRepository($app), new TransactionManager($runtime));
        $now = new \DateTimeImmutable('2026-12-21 09:00:00 UTC');
        $domain = str_repeat('a', 32);

        self::assertSame(AbuseHoldResult::DONE, $store->place($domain, 'phishing', 'Report from the registrar', str_repeat('1', 32), $now)->result);
        self::assertSame(AbuseHoldResult::DONE, $store->recordRegistrarHold($domain, str_repeat('1', 32), $now)->result);
        self::assertSame(AbuseHoldResult::DONE, $store->release($domain, 'Resolved', str_repeat('2', 32), $now)->result);
        self::assertNull($store->open($domain));

        self::assertDenied($app, 'DELETE FROM domain_abuse_holds');
        self::assertDenied($app, "UPDATE domain_abuse_holds SET category = 'spam'");
        self::assertDenied($app, "UPDATE domain_abuse_holds SET reason = 'x'");
        self::assertDenied($app, "UPDATE domain_abuse_holds SET placed_by = REPEAT('2', 32)");
    }

    public function testTheRuntimeUserReadsAndRecordsARenewalOnceButNeverRewritesIt(): void
    {
        // Provisioning PV-146: the store's own statements, as the runtime user (SELECT and INSERT on domain_renewals only).
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::seedOrderLine();
        $owner = self::pdo();
        $owner->exec("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                    VALUES (REPEAT('a', 32), REPEAT('d', 32), REPEAT('o', 32), 1, 'grants-test.com', 'domainnameapi', NULL, 1, NOW(6), '2027-12-12 10:00:00')");
        $owner->exec("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id, renews_domain_id)
                    VALUES (REPEAT('o', 32), 2, 'domain_renew', 'grants-test.com', 1, 100, 0, 100, 100, 'domainnameapi', 50, 'USD', REPEAT('f', 32), REPEAT('a', 32))");

        $app = self::runtime();
        $store = new MysqlRenewalStore(new PdoConnection($app), new PdoRepository($app));
        $line = $store->line(str_repeat('o', 32), 2);
        self::assertNotNull($line);
        $at = new \DateTimeImmutable('2026-12-14 10:00:00 UTC');
        $renewal = static fn (): RenewedDomain => new RenewedDomain(bin2hex(random_bytes(16)), str_repeat('a', 32), str_repeat('o', 32), 2, 1, $line->expiresBefore, $line->expiresBefore->modify('+1 year'), true, $at);
        $store->record($renewal());
        $store->record($renewal());
        self::assertEquals(1, self::scalar($app, 'SELECT COUNT(*) FROM domain_renewals'), 'a second record of the same line is a no-op');
        self::assertDenied($app, 'UPDATE domain_renewals SET expires_at = expires_at + INTERVAL 1 YEAR');
        self::assertDenied($app, 'DELETE FROM domain_renewals');
    }

    public function testTheRuntimeUserMarksRecordsAndPurgesATransferInButNeverRewritesOrDeletesIt(): void
    {
        // Provisioning PV-262, PV-267: the store's own statements, as the runtime user (UPDATE only on the code, purge and progress columns).
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::seedOrderLine();
        $owner = self::pdo();
        $owner->exec("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id, whois_privacy)
                    VALUES (REPEAT('o', 32), 2, 'domain_transfer_in', 'moving-test.com', 1, 100, 0, 100, 100, 'domainnameapi', 50, 'USD', REPEAT('f', 32), 'private')");
        $owner->exec("INSERT INTO domain_transfers_in (order_id, line_no, sealed_auth_code, created_at) VALUES (REPEAT('o', 32), 2, REPEAT('s', 80), NOW(6))");

        $app = self::runtime();
        $runtime = new PdoConnection($app);
        $store = new MysqlDomainTransfersIn($runtime, new PdoRepository($app), new TransactionManager($runtime));
        $at = new \DateTimeImmutable('2026-12-19 09:00:00 UTC');
        $store->markSent(str_repeat('o', 32), 2, $at);
        $done = static fn (): TransferredDomain => new TransferredDomain(bin2hex(random_bytes(16)), str_repeat('d', 32), str_repeat('o', 32), 2, 'moving-test.com', 'domainnameapi', true, $at, $at->modify('+1 year'));
        $store->record($done());
        $store->record($done());
        self::assertEquals(1, self::scalar($app, "SELECT COUNT(*) FROM domains WHERE name = 'moving-test.com'"), 'a second record of the same line is a no-op');
        self::assertNull(self::scalar($app, 'SELECT sealed_auth_code FROM domain_transfers_in'), 'the code is purged on completion');
        self::assertDenied($app, 'UPDATE domain_transfers_in SET created_at = NOW(6)');
        self::assertDenied($app, "UPDATE domain_transfers_in SET order_id = REPEAT('x', 32)");
        self::assertDenied($app, 'DELETE FROM domain_transfers_in');
    }

    public function testTheRuntimeUserQueuesLocksAndWatchesTransfersOutButNeverRewritesWhoAsked(): void
    {
        // Provisioning PV-275, PV-281: the store's own statements, including the order-row lock, as the runtime user.
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::seedOrderLine();
        self::pdo()->exec("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                    VALUES (REPEAT('a', 32), REPEAT('d', 32), REPEAT('o', 32), 1, 'grants-test.com', 'domainnameapi', NULL, 1, NOW(6), NOW(6) + INTERVAL 1 YEAR)");
        $app = self::runtime();
        $runtime = new PdoConnection($app);
        $repo = new PdoRepository($app);
        $tx = new TransactionManager($runtime);
        $store = new MysqlDomainLocks($runtime, $repo, $tx, new MysqlDomainPrivacyStore($runtime, $repo, $tx));
        $at = new \DateTimeImmutable('2026-12-19 09:00:00 UTC');

        self::assertTrue($store->queueLock(str_repeat('a', 32), str_repeat('d', 32), $at));
        $claimed = $store->claim($at, 600);
        self::assertNotNull($claimed);
        self::assertTrue($store->finish($claimed, JobState::Succeeded, null, null, $at));
        self::assertTrue($store->checked(str_repeat('a', 32), str_repeat('d', 32), TransferOutStatus::PENDING, $at));
        self::assertTrue($store->checked(str_repeat('a', 32), str_repeat('d', 32), TransferOutStatus::GONE, $at));
        self::assertDenied($app, "UPDATE domain_lock_requests SET kind = 'unlock'");
        self::assertDenied($app, "UPDATE domain_lock_requests SET actor_id = REPEAT('e', 32)");
        self::assertDenied($app, 'DELETE FROM domain_lock_requests');
        self::assertDenied($app, "UPDATE domain_transfers_out SET domain_id = REPEAT('b', 32)");
        self::assertDenied($app, 'DELETE FROM domain_transfers_out');
    }

    public function testTheRuntimeUserFlipsSwitchesButNeverRewritesOrDeletesTheirHistory(): void
    {
        // THREAT-MODEL-OPERATING-SWITCHES OS-10, OS-T3, OS-T5: the store's own statements as the runtime user.
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        $app = self::runtime();
        $runtime = new PdoConnection($app);
        $store = new MysqlSwitchStore($runtime, new PdoRepository($app));
        $tx = new TransactionManager($runtime);
        $at = new \DateTimeImmutable('2026-12-20 09:00:00 UTC');
        $id = str_repeat('c', 32);

        $tx->transaction(static function () use ($store, $at, $id): void {
            self::assertFalse($store->lockSwitch('registrar_writes', '', $at));
            $store->addChange($id, 'registrar_writes', '', 'turn_on', 'Launch', str_repeat('a', 32), $at, $at->modify('+24 hours'), 'open');
            self::assertSame([$id], $store->openRequests('registrar_writes', ''));
            self::assertNotNull($store->changeForUpdate($id));
            $store->decide($id, 'approved', str_repeat('b', 32), $at);
            $store->setSwitch('registrar_writes', '', true, str_repeat('b', 32), $at, $id);
        });
        self::assertContains(['switch' => 'registrar_writes', 'scope' => ''], $store->onSwitches());
        // OS-14: a "New domain orders" setting, with its history row.
        $tx->transaction(static function () use ($store, $at): void {
            self::assertSame('backup', $store->lockLevel('new_orders', 'namecheap', $at));
            $store->addChange(str_repeat('d', 32), 'new_orders', 'namecheap', 'turn_off', 'Pause', str_repeat('a', 32), $at, null, 'done', 'paused');
            $store->setLevel('new_orders', 'namecheap', 'paused', str_repeat('a', 32), $at, str_repeat('d', 32));
        });
        self::assertContains(['scope' => 'namecheap', 'level' => 'paused'], $store->orderLevels());
        // THREAT-MODEL-HOSTING.md HO-94: a test customer is added and removed, never edited.
        $sales = new MysqlHostingSalesStore($runtime, new PdoRepository($app));
        self::assertSame('off', $sales->level());
        self::assertNull($sales->accountOwnedBy(hash('sha256', 'nobody@example.test')));
        self::assertSame([], $sales->testCustomers());
        self::assertFalse($sales->remove(str_repeat('e', 32)));
        self::assertDenied($app, "UPDATE hosting_test_customers SET added_by = REPEAT('e', 32)");
        self::assertDenied($app, "UPDATE operating_switches SET switch_key = 'dns_writes'");
        self::assertDenied($app, 'DELETE FROM operating_switches');
        self::assertDenied($app, "UPDATE operating_switch_changes SET reason = 'nothing to see'");
        self::assertDenied($app, "UPDATE operating_switch_changes SET requested_by = REPEAT('e', 32)");
        self::assertDenied($app, 'DELETE FROM operating_switch_changes');
    }

    public function testTheRuntimeUserQueuesAndRunsPrivacyChangesButNeverRewritesWhoAskedOrTheConsent(): void
    {
        // Provisioning PV-116, PV-T77: the store's own statements, including the order-row lock, as the runtime user.
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::seedOrderLine();
        self::pdo()->exec("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                    VALUES (REPEAT('a', 32), REPEAT('d', 32), REPEAT('o', 32), 1, 'grants-test.com', 'spaceship', NULL, 0, NOW(6), NOW(6) + INTERVAL 1 YEAR)");
        $app = self::runtime();
        $connection = new PdoConnection($app);
        $store = new MysqlDomainPrivacyStore($connection, new PdoRepository($app), new TransactionManager($connection));
        $domainId = str_repeat('a', 32);
        $at = new \DateTimeImmutable('2026-12-14 09:00:00 UTC');

        $added = $store->add(new NewPrivacyChange($domainId, str_repeat('d', 32), WhoisPrivacy::Public, NewPrivacyChange::CUSTOMER, str_repeat('e', 32), null, $at, $at), 5, 86400);
        self::assertSame(PrivacyRequestResult::ADDED, $added->result);
        $claimed = $store->claim($at, 600);
        self::assertNotNull($claimed);
        self::assertTrue($store->finish($claimed, JobState::Succeeded, null, null, $at));
        self::assertSame(WhoisPrivacy::Public, $store->find(str_repeat('d', 32), $domainId)?->privacy);
        $staff = $store->add(new NewPrivacyChange($domainId, null, WhoisPrivacy::Private, NewPrivacyChange::STAFF, str_repeat('b', 32), 'Asked by phone', null, $at), 5, 86400);
        self::assertSame(PrivacyRequestResult::ADDED, $staff->result);

        foreach (["privacy = 'private'", "actor_id = REPEAT('x', 32)", 'consent_at = NULL', "requested_by = 'staff'", "reason = 'x'", 'requested_at = NOW(6)'] as $set) {
            self::assertDenied($app, 'UPDATE domain_privacy_changes SET ' . $set);
        }
        self::assertDenied($app, 'DELETE FROM domain_privacy_changes');
    }

    public function testTheRuntimeUserQueuesAndRunsNameServerChangesButNeverRewritesTheHostsOrWhoAsked(): void
    {
        // Provisioning PV-168: the store's own statements, including the order-row lock, as the runtime user.
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::seedOrderLine();
        self::pdo()->exec("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                    VALUES (REPEAT('a', 32), REPEAT('d', 32), REPEAT('o', 32), 1, 'grants-test.com', 'domainnameapi', NULL, 0, NOW(6), NOW(6) + INTERVAL 1 YEAR)");
        $app = self::runtime();
        $connection = new PdoConnection($app);
        $repository = new PdoRepository($app);
        $transactions = new TransactionManager($connection);
        $domains = new MysqlDomainPrivacyStore($connection, $repository, $transactions);
        $store = new MysqlDomainNameServerStore($connection, $repository, $transactions, $domains);
        $domainId = str_repeat('a', 32);
        $at = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $added = $store->add(new NewNameServerChange($domainId, str_repeat('d', 32), ['ns1.host.net', 'ns2.host.net'], str_repeat('e', 32), $at), 5, 86400);
        self::assertSame(NameServerRequestResult::ADDED, $added->result);
        $claimed = $store->claim($at, 600);
        self::assertNotNull($claimed);
        self::assertTrue($store->finish($claimed, JobState::Succeeded, null, null, $at));
        self::assertSame(['ns1.host.net', 'ns2.host.net'], $domains->find(str_repeat('d', 32), $domainId)?->nameServers);

        foreach (["nameservers = 'ns1.evil.net,ns2.evil.net'", "actor_id = REPEAT('x', 32)", "domain_id = REPEAT('b', 32)", 'requested_at = NOW(6)'] as $set) {
            self::assertDenied($app, 'UPDATE domain_nameserver_changes SET ' . $set);
        }
        self::assertDenied($app, 'DELETE FROM domain_nameserver_changes');
    }

    public function testTheRuntimeUserEditsDnsRecordsButNeverRewritesWhichSetAChangeIsFor(): void
    {
        // Domain management DM-1, DM-2: the store's own statements, including the order-row lock, as the runtime user.
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
        self::seedOrderLine();
        self::pdo()->exec("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                    VALUES (REPEAT('a', 32), REPEAT('d', 32), REPEAT('o', 32), 1, 'grants-test.com', 'domainnameapi', NULL, 1, NOW(6), NOW(6) + INTERVAL 1 YEAR)");
        $app = self::runtime();
        $connection = new PdoConnection($app);
        $repository = new PdoRepository($app);
        $transactions = new TransactionManager($connection);
        $store = new MysqlDnsZoneStore($connection, $repository, $transactions, new MysqlDomainPrivacyStore($connection, $repository, $transactions));
        $domainId = str_repeat('a', 32);
        $at = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $record = DnsRecord::parse(['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1'], 'grants-test.com');
        $added = $store->apply(DnsEdit::add($domainId, str_repeat('d', 32), str_repeat('e', 32), $record, $at), 500, 120, 3600);
        self::assertSame(DnsEditResult::APPLIED, $added->result);
        $updated = $store->apply(DnsEdit::update($domainId, str_repeat('d', 32), str_repeat('e', 32), (string) $added->recordId, $record->withTtl(600), $at), 500, 120, 3600);
        self::assertSame(DnsEditResult::APPLIED, $updated->result);
        $claimed = $store->claim($at, 600);
        self::assertNotNull($claimed);
        self::assertTrue($store->finish($claimed, JobState::Succeeded, null, null, $at));
        self::assertSame(DnsEditResult::APPLIED, $store->apply(DnsEdit::delete($domainId, str_repeat('d', 32), str_repeat('e', 32), (string) $added->recordId, $at), 500, 120, 3600)->result);

        foreach (["domain_id = REPEAT('b', 32)", "account_id = REPEAT('b', 32)", 'created_at = NOW(6)'] as $set) {
            self::assertDenied($app, 'UPDATE dns_records SET ' . $set);
        }
        foreach (["name = 'mail'", "type = 'MX'", "actor_id = REPEAT('x', 32)", "domain_id = REPEAT('b', 32)", 'requested_at = NOW(6)'] as $set) {
            self::assertDenied($app, 'UPDATE dns_changes SET ' . $set);
        }
        self::assertDenied($app, 'DELETE FROM dns_changes');
    }

    public function testATableWithoutAPolicyStopsTheRelease(): void
    {
        self::pdo()->exec('CREATE TABLE pc_itest_unlisted (id INT PRIMARY KEY)');
        [$connection, $repository] = self::owner();

        $this->expectException(GrantsRefused::class);
        $this->expectExceptionMessage('pc_itest_unlisted');
        (new RuntimeGrants($connection, $repository))->apply(self::USER);
    }

    /** Deploy pipeline §12, RB-2: going back to a release that does not know a newer table. */
    public function testAnOlderReleaseGetsItsOwnRightsBackAndNoneOnANewerTable(): void
    {
        self::pdo()->exec('CREATE TABLE pc_itest_unlisted (id INT PRIMARY KEY)');
        self::root()->exec("GRANT SELECT ON `paxoficloud`.`pc_itest_unlisted` TO '" . self::USER . "'@'%'");
        self::root()->exec("GRANT SELECT ON `paxoficloud`.`accounts` TO '" . self::USER . "'@'%'");
        [$connection, $repository] = self::owner();
        $result = (new RuntimeGrants($connection, $repository))->apply(self::USER, olderRelease: true);

        self::assertSame(count(RuntimeGrants::POLICY) + 1, $result['tables']);
        $app = self::runtime();
        $app->exec("INSERT INTO accounts (id, type, name) VALUES (REPEAT('d', 32), 'personal', 'T')");
        self::assertDenied($app, 'SELECT * FROM pc_itest_unlisted');
        self::assertDenied($app, 'DELETE FROM audit_events');
    }

    public function testReapplyingRemovesPrivilegesGrantedOutsideThePolicy(): void
    {
        self::root()->exec("GRANT UPDATE, DELETE ON `paxoficloud`.`audit_events` TO '" . self::USER . "'@'%'");
        [$connection, $repository] = self::owner();
        (new RuntimeGrants($connection, $repository))->apply(self::USER);

        self::assertDenied(self::runtime(), 'DELETE FROM audit_events');
    }

    public function testInvalidUserNamesAreRefused(): void
    {
        [$connection, $repository] = self::owner();
        $this->expectException(GrantsRefused::class);
        (new RuntimeGrants($connection, $repository))->apply("x'@'%' WITH GRANT OPTION --");
    }

    /** An account, its owner, a fulfilling order and one domain line, written by the schema owner. */
    private static function seedOrderLine(): void
    {
        $owner = self::pdo();
        $owner->exec("INSERT INTO accounts (id, type, name) VALUES (REPEAT('d', 32), 'personal', 'T')");
        $owner->exec("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
                    VALUES (REPEAT('e', 32), 'g@example.test', REPEAT('9', 64), 'G', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))");
        $owner->exec("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                        billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
                    VALUES (REPEAT('o', 32), 'PXO-2026-000001', REPEAT('d', 32), REPEAT('e', 32), 'fulfilling', 'NGN', 100, 0, 100, 'NG', 'VAT', 750,
                        'NG', NULL, 0, 'v1', 'key-0000000000000001', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))");
        $owner->exec("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
                    VALUES (REPEAT('o', 32), 1, 'domain_register', 'grants-test.com', 1, 100, 0, 100, 100, 'domainnameapi', 50, 'USD', REPEAT('f', 32))");
    }

    private static function assertDenied(PDO $pdo, string $sql): void
    {
        try {
            $pdo->exec($sql);
            self::fail('Runtime user was allowed: ' . $sql);
        } catch (PDOException $e) {
            $code = $e->errorInfo[1] ?? null;
            self::assertContains(is_int($code) ? $code : 0, [1142, 1143, 1044], $sql . ' → ' . $e->getMessage());
        }
    }

    /**
     * Reads the database each time, so PHPStan must not reuse an earlier result.
     *
     * @phpstan-impure
     *
     * @return list<SyncDomain>
     */
    private static function syncDue(MysqlDomainSyncStore $store, \DateTimeImmutable $now, string $key): array
    {
        return $store->due([$key], $now->modify('-24 hours'), $now->modify('-7 days'), $now->modify('-90 days'), 40);
    }

    private static function scalar(PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    /** @return array{PdoConnection, PdoRepository} */
    private static function owner(): array
    {
        $pdo = self::pdo();

        return [new PdoConnection($pdo), new PdoRepository($pdo)];
    }

    private static function runtime(): PDO
    {
        return new PDO(self::env('DB_DSN'), self::USER, self::PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    }

    private static function root(): PDO
    {
        return new PDO(self::env('DB_DSN'), 'root', self::env('DB_ROOT_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
