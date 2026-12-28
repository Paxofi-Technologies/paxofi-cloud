<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Hosting\HostingLineChoice;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Staff\Session\StaffSessions;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Http\HttpRuntime;
use PaxofiCloud\Http\RequestFactory;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Http\StaffSessionCookie;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Email\OutboxSealer;
use PaxofiCloud\Tests\Support\ApiContract;
use PaxofiCloud\Tests\Support\TenantIsolationCases;

/**
 * THREAT-MODEL-IDENTITY §6.7 (ACC-002, T-35, T-37): Mallory, a signed-in
 * customer, sends every route that names an object with one of Alice's. Each
 * answer must be exactly the answer for an object that does not exist, and
 * nothing of Alice's may change. Then Alice sends the same request and must
 * get a different answer, which shows that the request reaches the object.
 */
final class TenantIsolationRouteTest extends HostingIntegrationTestCase
{
    private const string ORIGIN = 'https://cloud.example.test';
    private const string DOMAIN = 'simulate-verified-shop.com';

    /** A request for the routes that name no object of the account; the rest send no fields. */
    private const array REQUESTS = [
        'GET /api/v1/domains/search' => ['name' => 'shop'],
        'POST /api/v1/domains/check' => ['domains' => ['shop.com']],
        'GET /api/v1/domains/check' => ['id' => '00000000000000000000000000000000'],
        'POST /api/v1/account/mfa/totp/setup' => ['password' => TenantIsolationCases::PASSWORD],
        'POST /api/v1/account/sessions/revoke-others' => ['password' => TenantIsolationCases::PASSWORD],
        'POST /api/v1/account/email' => ['email' => 'new@example.test', 'password' => TenantIsolationCases::PASSWORD],
        'POST /api/v1/account/billing' => ['full_name' => 'Alice Test', 'address_line1' => '9 Other Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000001'],
        'GET /api/v1/credit/top-ups/options' => ['amount' => 500_000],
        'POST /api/v1/credit/top-ups' => ['amount' => 500_000, 'gateway' => 'paystack'],
        'POST /api/v1/cart/domains' => ['domain' => 'fresh-name-one.com'],
        'POST /api/v1/cart/hosting' => ['plan' => 'business', 'cycle' => 'annual', 'domain' => 'simulate-verified-more.com', 'source' => 'outside'],
        'GET /api/v1/hosting/domain-proof' => ['domain' => 'simulate-verified-next.com'],
        'POST /api/v1/hosting/domain-proof' => ['domain' => 'simulate-verified-next.com', 'check' => false],
        'GET /api/v1/domains/transfer-in' => ['domain' => 'fresh-name-one.com'],
        'POST /api/v1/domains/transfer-in' => ['domain' => 'fresh-name-one.com', 'auth_code' => 'abcDEF123!', 'accept_terms' => false, 'contact_consent' => true],
        'POST /api/v1/domains/existing' => ['domain' => 'some-old-name.com'],
    ];

    private string $mallory;
    private string $malloryId;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('APP_URL=' . self::ORIGIN);
        putenv('EMAIL_OUTBOX_PUBLIC_KEY=' . OutboxSealer::generateKeyPair()['public']);
        $this->mallory = bin2hex(random_bytes(16));
        $this->malloryId = bin2hex(random_bytes(16));
        $password = password_hash(TenantIsolationCases::PASSWORD, PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
        self::pdo()->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Mallory')")->execute([$this->mallory]);
        self::pdo()->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'mallory@example.test', ?, 'Mallory', '+2348000000001', ?, 'active', 'v1', NOW(6), NOW(6))")
            ->execute([$this->malloryId, hash('sha256', 'mallory@example.test'), $password]);
        self::pdo()->prepare('UPDATE identities SET password_hash = ? WHERE id = ?')->execute([$password, self::ALICE_ID]);
        self::pdo()->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([$this->mallory, $this->malloryId]);
        $this->billing->save($this->mallory, BillingDetails::fromInput([
            'full_name' => 'Mallory Test', 'address_line1' => '9 Other Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000001',
        ]), Currency::NGN, $this->clock->now());
    }

    protected function tearDown(): void
    {
        putenv('APP_URL');
        putenv('EMAIL_OUTBOX_PUBLIC_KEY');
        parent::tearDown();
    }

    public function testNoRouteReachesAnotherAccountsObject(): void
    {
        $alice = $this->session(self::ALICE_ID, self::ALICE);
        $mallory = $this->session($this->malloryId, $this->mallory);
        $theirs = $this->objects($alice);
        $before = $this->everythingOfAlice($theirs);
        self::assertGreaterThan(12, count($before), 'the snapshot covers the tables that hold her data');

        $wrong = [];
        $refused = [];
        foreach (TenantIsolationCases::NAMES_AN_OBJECT as $route => $input) {
            $foreign = $this->answer($mallory, $route, $this->fill($input, $theirs));
            $missing = $this->answer($mallory, $route, $this->fill($input, array_map(static fn (string $id): string => substr(bin2hex(random_bytes(32)), 0, strlen($id)), $theirs)));
            $refused[$route] = $foreign;
            if ($foreign !== $missing) {
                $wrong[] = $route . ' tells another account\'s object from a missing one: ' . implode(' ', $foreign) . ' / ' . implode(' ', $missing);
            }
            if ($foreign[0] !== (TenantIsolationCases::NOT_404[$route] ?? 404)) {
                $wrong[] = $route . ' answers ' . implode(' ', $foreign);
            }
        }
        self::assertSame([], $wrong);
        self::assertSame($before, $this->everythingOfAlice($theirs), 'nothing of Alice\'s changed');

        // The control, last because it changes things: for Alice the same request finds the object.
        foreach (TenantIsolationCases::NAMES_AN_OBJECT as $route => $input) {
            $own = $this->answer($alice, $route, $this->fill($input, $theirs));
            if ($own === ($refused[$route] ?? null) || in_array($own[0], [400, 401, 429, 500, 503], true)) {
                $wrong[] = $route . ' does not reach the object for its owner: ' . implode(' ', $own);
            }
        }
        self::assertSame([], $wrong);
    }

    /**
     * docs/engineering/API-CONTRACT.md against real answers, one request per
     * customer route: a good answer has the listed status and fields, and a
     * refusal is a problem document with a listed code and status.
     */
    public function testEveryAnswerKeepsTheContract(): void
    {
        $alice = $this->session(self::ALICE_ID, self::ALICE);
        $theirs = $this->objects($alice);
        $routes = ApiContract::routes();
        $errors = ApiContract::errors();
        // Signing out ends the session, so it goes last.
        uksort($routes, static fn (string $a, string $b): int => str_ends_with($a, '/sign-out') <=> str_ends_with($b, '/sign-out'));
        $wrong = [];
        $good = 0;
        foreach ($routes as $route => $row) {
            $response = $this->send($alice, $route, $this->fill(TenantIsolationCases::NAMES_AN_OBJECT[$route] ?? self::REQUESTS[$route] ?? [], $theirs));
            $status = $response->status();
            $body = json_decode($response->body(), true);
            $seen = $route . ' answered ' . $status . ' ' . substr($response->body(), 0, 200);
            if ($status >= 400) {
                $code = is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : '';
                if ($status >= 500 || !str_starts_with((string) $response->header('content-type'), 'application/problem+json') || !in_array($status, $errors[$code] ?? [], true)) {
                    $wrong[] = $seen;
                }
                continue;
            }
            ++$good;
            $fields = is_array($body) ? array_map(strval(...), array_keys($body)) : [];
            if (!in_array($status, $row['statuses'], true) || array_diff($fields, $row['returns']) !== [] || array_diff($row['returns'], $fields) !== []) {
                $wrong[] = $seen;
            }
        }
        self::assertSame([], $wrong);
        self::assertGreaterThan(55, $good, 'most requests must reach a good answer, or this test compares little');
    }

    /** T-31: a customer's session is nothing to the staff console, and a staff member's is nothing to the customer API. */
    public function testCustomerAndStaffSessionsAreNotInterchangeable(): void
    {
        putenv('ADMIN_URL=https://admin.example.test');
        try {
            self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, webauthn_user_handle, status, created_at) VALUES (?, 'staff@example.test', REPEAT('5', 64), 'Staff', REPEAT('s', 32), 'active', NOW(6))")->execute([self::STAFF]);
            $customer = $this->session(self::ALICE_ID, self::ALICE);
            $staff = Resolve::get(AppFactory::create(self::basePath())->container(), StaffSessions::class)->issue(self::STAFF, ClientContext::from('198.18.7.7', 'test', null, null, null, 'test'));
            self::assertSame(200, $this->read('cloud.example.test', '/api/v1/auth/session', SessionCookie::NAME, $customer->sessionId));
            self::assertSame(200, $this->read('admin.example.test', '/admin-api/v1/notifications', StaffSessionCookie::NAME, $staff->sessionId));
            foreach ([SessionCookie::NAME, StaffSessionCookie::NAME] as $cookie) {
                foreach (['/admin-api/v1/notifications', '/admin-api/v1/orders', '/admin-api/v1/refunds', '/admin-api/v1/staff'] as $path) {
                    self::assertSame(401, $this->read('admin.example.test', $path, $cookie, $customer->sessionId), $path);
                }
                foreach (['/api/v1/auth/session', '/api/v1/orders', '/api/v1/domains'] as $path) {
                    self::assertSame(401, $this->read('cloud.example.test', $path, $cookie, $staff->sessionId), $path);
                }
            }
        } finally {
            putenv('ADMIN_URL');
        }
    }

    private function read(string $host, string $path, string $cookie, string $sessionId): int
    {
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'REMOTE_ADDR' => '198.18.8.8', 'HTTP_HOST' => $host, 'HTTP_COOKIE' => $cookie . '=' . $sessionId];

        return (new HttpRuntime(AppFactory::create(self::basePath())))->handle((new RequestFactory())->fromGlobals($server, []))->status();
    }

    /** @return array<string, string> one of each object of Alice's, by the name the cases use */
    private function objects(IssuedSession $alice): array
    {
        $service = $this->hosted(self::DOMAIN);
        $order = $this->only('SELECT order_id AS v FROM hosting_services');
        $this->paid('simulate-verified-old.com');
        $this->work();
        $ended = $this->only("SELECT id AS v FROM hosting_services WHERE domain = 'simulate-verified-old.com'");
        $unpaid = $this->unpaid('alice-new.com');
        $invoice = $this->only("SELECT id AS v FROM invoices WHERE order_id = '" . $unpaid . "'");
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $payment = new NewPaymentAttempt(bin2hex(random_bytes(16)), PaymentReference::generate($now), self::ALICE, $invoice, self::ALICE_ID, Gateway::Paystack, Money::of(2_150_000, 'NGN'), 'pay-' . $unpaid, hash('sha256', $unpaid), $now);
        self::assertTrue($this->attempts->create($payment));
        self::assertTrue($this->attempts->markCheckoutReady($payment->id, 'https://checkout.paystack.com/abc', $now, $now->modify('+1 day')));

        $ids = ['order' => $order, 'unpaid' => $unpaid, 'payment' => $payment->id, 'service' => $service, 'ended' => $ended];
        foreach (['credit_note', 'domain', 'record', 'claim', 'opening', 'notice'] as $name) {
            $ids[$name] = bin2hex(random_bytes(16));
        }
        $this->insertRest($ids);

        $added = $this->send($alice, 'POST /api/v1/cart/hosting', ['plan' => 'business', 'cycle' => 'annual', 'domain' => 'simulate-verified-next.com', 'source' => 'outside']);
        self::assertSame(200, $added->status(), $added->body());
        $review = $this->send($alice, 'POST /api/v1/checkout/review', []);
        self::assertSame(201, $review->status(), $review->body());

        return $ids + ['cart_item' => self::idIn($added, 16), 'review' => self::idIn($review, 32), 'session' => $this->session(self::ALICE_ID, self::ALICE)->session->publicId(), 'plan' => str_repeat('0', 64)];
    }

    /** @param array<string, string> $ids */
    private function insertRest(array $ids): void
    {
        $invoice = $this->only("SELECT id AS v FROM invoices WHERE order_id = '" . $ids['order'] . "'");
        $attempt = $this->only("SELECT id AS v FROM payment_attempts WHERE invoice_id = '" . $invoice . "'");
        $refund = bin2hex(random_bytes(16));
        $entry = bin2hex(random_bytes(16));
        $rows = [
            ["INSERT INTO staff_members (id, email, email_lookup, full_name, webauthn_user_handle, status, created_at) VALUES (?, 'staff@example.test', REPEAT('5', 64), 'Staff', REPEAT('s', 32), 'active', NOW(6))", [self::STAFF]],
            ["INSERT INTO seller_details (id, legal_name, address, tin, updated_by, updated_at) VALUES (1, 'Seller Ltd', '1 Seller Street, Lagos', '12345678-0001', ?, NOW(6))", [self::STAFF]],
            ["INSERT INTO refunds (id, account_id, attempt_id, invoice_id, destination, state, amount_minor, currency, reason, needs_approval, requested_via, requested_at, completed_at, state_changed_at)
                VALUES (?, ?, ?, ?, 'credit', 'completed', 107500, 'NGN', 'provisioning_failed', 0, 'compensation', NOW(6), NOW(6), NOW(6))", [$refund, self::ALICE, $attempt, $invoice]],
            ["INSERT INTO credit_notes (id, number, account_id, invoice_id, refund_id, currency, net_minor, tax_minor, surcharge_minor, total_minor, issued_at)
                VALUES (?, 'CN-2026-000901', ?, ?, ?, 'NGN', 100000, 7500, 0, 107500, NOW(6))", [$ids['credit_note'], self::ALICE, $invoice, $refund]],
            ["INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                VALUES (?, ?, ?, 1, ?, 'domainnameapi', NULL, 1, NOW(6) - INTERVAL 300 DAY, NOW(6) + INTERVAL 65 DAY)", [$ids['domain'], self::ALICE, $ids['order'], self::DOMAIN]],
            ["INSERT INTO dns_records (id, account_id, domain_id, name, type, ttl, content, created_at, updated_at) VALUES (?, ?, ?, 'www', 'A', 3600, '192.0.2.10', NOW(6), NOW(6))", [$ids['record'], self::ALICE, $ids['domain']]],
            ["INSERT INTO registrar_domains (id, registrar, name, active, owner_due_at, first_seen_at, last_seen_at) VALUES (?, 'domainnameapi', 'alice-old.com', 1, NOW(6), NOW(6), NOW(6))", [$entry]],
            ["INSERT INTO domain_claims (id, account_id, name, state, requested_at, registrar_domain_id, owner_hash, code_hash, sent_at, next_attempt_at)
                VALUES (?, ?, 'alice-old.com', 'sent', NOW(6), ?, REPEAT('a', 64), ?, NOW(6), NOW(6))", [$ids['claim'], self::ALICE, $entry, password_hash($ids['claim'] . '246810', PASSWORD_ARGON2ID)]],
            ["INSERT INTO hosting_open_requests (id, service_id, account_id, identity_id, app, public_key, requested_at) VALUES (?, ?, ?, ?, 'cpanel', ?, NOW(6))", [$ids['opening'], $ids['service'], self::ALICE, self::ALICE_ID, base64_encode(str_repeat('k', 32))]],
            ["INSERT INTO hosting_domain_proofs (id, account_id, domain, token, created_at, checked_at, last_code, verified_at)
                VALUES (?, ?, 'simulate-verified-next.com', REPEAT('b', 32), NOW(6), NOW(6), 'verified', NOW(6))", [bin2hex(random_bytes(16)), self::ALICE]],
            ["UPDATE hosting_services SET state = 'terminated', state_changed_at = NOW(6), renew = 0, paid_until = NOW(6) - INTERVAL 1 DAY WHERE id = ?", [$ids['ended']]],
            ["INSERT INTO hosting_closures (id, service_id, ended_at, kept_until) VALUES (?, ?, NOW(6) - INTERVAL 1 DAY, NOW(6) + INTERVAL 13 DAY)", [bin2hex(random_bytes(16)), $ids['ended']]],
            ["INSERT INTO customer_notices (id, identity_id, area, title, created_at) VALUES (?, ?, 'billing', 'Payment received', NOW(6))", [$ids['notice'], self::ALICE_ID]],
        ];
        foreach ($rows as [$sql, $values]) {
            self::pdo()->prepare($sql)->execute($values);
        }
    }

    /** The one value a query finds. */
    private function only(string $sql): string
    {
        $rows = self::rows($sql);
        self::assertCount(1, $rows, $sql);
        self::assertIsString($rows[0]['v']);

        return $rows[0]['v'];
    }

    /** The first ID of that length in an answer. */
    private static function idIn(HttpResponse $response, int $length): string
    {
        preg_match('/"id":"([0-9a-f]{' . $length . '})"/', $response->body(), $match);
        self::assertArrayHasKey(1, $match, $response->body());

        return $match[1];
    }

    private function unpaid(string $domain): string
    {
        $id = bin2hex(random_bytes(16));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->orders->place(new NewOrder(
            $id, bin2hex(random_bytes(16)), self::ALICE, self::ALICE_ID, Currency::NGN, new TaxRate('NG', 'VAT', new BasisPoints(750)), $this->details, 'NG', false,
            '2026-12-26', 'key-' . $id, hash('sha256', $id), $now, $now->modify('+72 hours'),
            [new NewOrderLine($domain, 2_000_000, 150_000, 2_500_000, null, 900, 'USD', null, hosting: new HostingLineChoice($this->planId, 'Starter', 'paxofi_starter', BillingCycle::Annual, DomainSource::Outside))],
        ));

        return $id;
    }

    private function session(string $identityId, string $accountId): IssuedSession
    {
        return Resolve::get(AppFactory::create(self::basePath())->container(), Sessions::class)
            ->issue($identityId, $accountId, ClientContext::from('198.18.7.7', 'test', null, null, null, 'test'));
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $ids
     * @return array<string, mixed>
     */
    private function fill(array $input, array $ids): array
    {
        return array_map(static fn (mixed $v): mixed => is_string($v) && str_starts_with($v, '{') ? ($ids[trim($v, '{}')] ?? str_repeat('0', 32)) : $v, $input);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{int, string} the status, and the body without the request's own ID
     */
    private function answer(IssuedSession $as, string $route, array $input): array
    {
        $response = $this->send($as, $route, $input);

        return [$response->status(), (string) preg_replace('/[a-f0-9]{8}(?:-[a-f0-9]{8}){3}/', 'request', $response->body())];
    }

    /** @param array<string, mixed> $input */
    private function send(IssuedSession $as, string $route, array $input): HttpResponse
    {
        [$method, $path] = explode(' ', $route);
        $app = AppFactory::create(self::basePath());
        // Checking the password again is limited per person; that limit has its own tests.
        Resolve::get($app->container(), RedisClient::class)->delete('pc:ratelimit:mfa:password:' . $as->session->identityId);
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'REMOTE_ADDR' => '198.18.' . random_int(0, 255) . '.' . random_int(1, 254), 'HTTP_COOKIE' => SessionCookie::NAME . '=' . $as->sessionId];
        if ($method === 'GET') {
            $server['REQUEST_URI'] .= '?' . http_build_query($input);
        } else {
            fwrite($stream, json_encode((object) $input, JSON_THROW_ON_ERROR));
            rewind($stream);
            $server += ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => self::ORIGIN, 'HTTP_X_CSRF_TOKEN' => $as->csrfToken, 'HTTP_IDEMPOTENCY_KEY' => bin2hex(random_bytes(16))];
        }

        return (new HttpRuntime($app))->handle((new RequestFactory())->fromGlobals($server, $method === 'GET' ? $input : [], $stream));
    }

    /**
     * Every row that carries one of Alice's IDs, table by table, whatever the
     * table: a new table is covered without a change here.
     *
     * @param array<string, string> $theirs
     * @return array<string, string> table => a hash of its rows
     */
    private function everythingOfAlice(array $theirs): array
    {
        $ids = "'" . implode("','", [self::ALICE, self::ALICE_ID, ...array_values($theirs)]) . "'";
        $tables = [];
        foreach (self::rows("SELECT table_name AS t, column_name AS c FROM information_schema.columns
            WHERE table_schema = DATABASE() AND data_type = 'char' AND character_maximum_length = 32 ORDER BY table_name, column_name") as $row) {
            self::assertIsString($row['t']);
            self::assertIsString($row['c']);
            $tables[$row['t']][] = '`' . $row['c'] . '` IN (' . $ids . ')';
        }
        $found = [];
        foreach ($tables as $table => $where) {
            $rows = array_map(static fn (array $r): string => json_encode($r, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), self::rows('SELECT * FROM `' . $table . '` WHERE ' . implode(' OR ', $where) . ' LIMIT 1000'));
            if ($rows !== []) {
                sort($rows);
                $found[$table] = hash('sha256', implode("\n", $rows));
            }
        }

        return $found;
    }
}
