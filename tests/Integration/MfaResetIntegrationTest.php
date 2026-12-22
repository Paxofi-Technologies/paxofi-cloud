<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Configuration;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Http\HttpRuntime;
use PaxofiCloud\Http\RequestFactory;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Email\OutboxSealer;
use PaxofiCloud\Infrastructure\Identity\MysqlMfaResetStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;

/**
 * Support-led two-step reset through the real HTTP stack, MySQL 8.4 and Redis 7
 * (SRS IAM-013; THREAT-MODEL-IDENTITY §6.35, T-76..T-82). Staff scheduling is covered
 * by unit tests; here the rows are written directly and the customer's side is exercised,
 * with the second-person approval (migration 0071) proved against the real store.
 */
final class MfaResetIntegrationTest extends IntegrationTestCase
{
    private const string PASSWORD = 'Sup3r secret passphrase';

    private OutboxSealer $opener;
    private string $origin;
    private string $ip;
    private string $csrf = '';

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $pair = OutboxSealer::generateKeyPair();
        putenv('EMAIL_OUTBOX_PUBLIC_KEY=' . $pair['public']);
        $this->opener = OutboxSealer::forOpening($pair['public'], $pair['secret']);

        $app = AppFactory::create(self::basePath());
        $repository = Resolve::get($app->container(), Repository::class);
        (new Migrator(Resolve::get($app->container(), Connection::class), $repository, new MysqlAdvisoryLock($repository)))
            ->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $url = Resolve::get($app->container(), Configuration::class)->get('app.url');
        self::assertIsString($url);
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $this->origin = ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        // A fresh client IP per test keeps the Redis rate-limit windows apart.
        $this->ip = '198.20.' . random_int(0, 255) . '.' . random_int(1, 254);
    }

    protected function tearDown(): void
    {
        putenv('EMAIL_OUTBOX_PUBLIC_KEY');
        parent::tearDown();
    }

    public function testADueResetIsAppliedAtTheNextPasswordSignInAndRemovesTwoStep(): void
    {
        $email = $this->activeCustomer();
        $identity = $this->turnOnTwoStep($email);
        self::assertSame('{"status":"mfa_required"}', $this->post('/api/v1/auth/sign-in', ['email' => $email, 'password' => self::PASSWORD])->body());

        $this->insertReset($identity, 'due-token', due: true);

        $session = $this->signIn($email);
        self::assertSame(0, self::rowCount("SELECT COUNT(*) FROM identity_totp WHERE identity_id = '{$identity}'"));
        self::assertSame(0, self::rowCount("SELECT COUNT(*) FROM identity_recovery_codes WHERE identity_id = '{$identity}'"));
        self::assertSame(1, self::rowCount('SELECT COUNT(*) FROM mfa_resets WHERE completed_at IS NOT NULL'));
        self::assertSame(1, self::rowCount("SELECT COUNT(*) FROM audit_events WHERE event_type = 'identity.mfa_reset_completed'"));
        $status = $this->get('/api/v1/account/mfa/reset', $session);
        self::assertSame(200, $status->status());
        self::assertSame('{"reset_scheduled_for":null}', $status->body());
    }

    public function testTheCancelLinkWorksOnceAndKeepsTwoStep(): void
    {
        $email = $this->activeCustomer();
        $identity = $this->turnOnTwoStep($email);
        $token = str_repeat('A', 43);
        $this->insertReset($identity, $token, due: false);

        self::assertSame(400, $this->post('/api/v1/auth/mfa-reset/cancel', ['token' => str_repeat('B', 43)])->status());
        $cancelled = $this->post('/api/v1/auth/mfa-reset/cancel', ['token' => $token]);
        self::assertSame(200, $cancelled->status());
        self::assertSame('{"status":"mfa_reset_cancelled"}', $cancelled->body());
        self::assertSame('customer', self::scalar('SELECT cancelled_by FROM mfa_resets', 'cancelled_by'));
        $again = $this->post('/api/v1/auth/mfa-reset/cancel', ['token' => $token]);
        self::assertSame(400, $again->status());
        self::assertStringContainsString('mfa_reset_link_invalid', $again->body());
        self::assertSame(1, self::rowCount("SELECT COUNT(*) FROM identity_totp WHERE identity_id = '{$identity}'"));
    }

    public function testARequestNobodyApprovedNeverAppliesAndTheDatabaseRefusesASelfApproval(): void
    {
        $email = $this->activeCustomer();
        $identity = $this->turnOnTwoStep($email);
        $store = $this->store();
        $id = bin2hex(random_bytes(16));
        $long = new \DateTimeImmutable('-3 days', new \DateTimeZone('UTC'));
        $store->request($id, $identity, str_repeat('b', 32), ['sign_in_inbox', 'phone_call'], 'TKT-9', $long);

        // T-81: an unapproved request has no wait, no link and no effect, however old.
        self::assertNull($store->openResetEffectiveAt($identity));
        self::assertSame('{"status":"mfa_required"}', $this->post('/api/v1/auth/sign-in', ['email' => $email, 'password' => self::PASSWORD])->body());
        self::assertSame(1, self::rowCount("SELECT COUNT(*) FROM identity_totp WHERE identity_id = '{$identity}'"));
        // Lapsed after a day: it neither blocks a new request nor can be approved.
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $cutoff = $now->modify('-1 day');
        self::assertFalse($store->hasOpenReset($identity, $cutoff));
        self::assertNull($store->awaitingApprovalForUpdate($id, $cutoff));

        foreach ([
            // The requester approving their own request (chk_mfa_resets_second_person).
            "UPDATE mfa_resets SET approved_by = staff_id, approved_at = UTC_TIMESTAMP(6), effective_at = UTC_TIMESTAMP(6) + INTERVAL 1 DAY, cancel_token_hash = REPEAT('a', 64) WHERE id = '{$id}'",
            // Half an approval: a wait without a link (chk_mfa_resets_approval).
            "UPDATE mfa_resets SET approved_by = REPEAT('c', 32), approved_at = UTC_TIMESTAMP(6), effective_at = UTC_TIMESTAMP(6) + INTERVAL 1 DAY WHERE id = '{$id}'",
        ] as $sql) {
            try {
                self::pdo()->exec($sql);
                self::fail('The database accepted: ' . $sql);
            } catch (\PDOException $e) {
                self::assertSame(3819, $e->errorInfo[1] ?? null, $e->getMessage());
            }
        }
    }

    public function testASecondMemberApprovesThenTheResetAppliesAndHoldsDomainControlForTwoDays(): void
    {
        $email = $this->activeCustomer();
        $identity = $this->turnOnTwoStep($email);
        $store = $this->store();
        $id = bin2hex(random_bytes(16));
        $now = new \DateTimeImmutable('-26 hours', new \DateTimeZone('UTC'));
        $store->request($id, $identity, str_repeat('b', 32), ['sign_in_inbox', 'phone_call'], 'TKT-10', $now);
        self::assertTrue($store->hasOpenReset($identity, $now->modify('-1 day')));

        $waiting = $store->awaitingApprovalForUpdate($id, $now->modify('-1 day'));
        self::assertNotNull($waiting);
        self::assertSame(str_repeat('b', 32), $waiting['staff_id']);
        self::assertSame($identity, $waiting['identity_id']);
        $store->approve($id, str_repeat('c', 32), hash('sha256', 'link'), $now->modify('+1 hour'), $now->modify('+25 hours'));
        self::assertNull($store->awaitingApprovalForUpdate($id, $now->modify('-1 day')), 'approved once');
        self::assertNotNull($store->openResetEffectiveAt($identity));
        $account = $waiting['account_id'];
        self::assertFalse($store->ownerRecentlyRecovered($account, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));

        // Due: the next password sign-in applies it, and domain control is held for 48 hours (PV-345).
        $this->signIn($email);
        self::assertSame(0, self::rowCount("SELECT COUNT(*) FROM identity_totp WHERE identity_id = '{$identity}'"));
        $later = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        self::assertTrue($store->ownerRecentlyRecovered($account, $later));
        self::assertTrue($store->ownerRecentlyRecovered($account, $later->modify('+47 hours')));
        self::assertFalse($store->ownerRecentlyRecovered($account, $later->modify('+49 hours')));
        $list = $store->recent($now->modify('-1 hour'));
        self::assertSame(str_repeat('c', 32), $list[0]['approved_by']);
        self::assertNotNull($list[0]['completed_at']);
    }

    public function testTheSecurityPageEndpointsNeedASession(): void
    {
        self::assertSame(401, $this->get('/api/v1/account/mfa/reset', null)->status());
        self::assertSame(401, $this->post('/api/v1/account/mfa/reset/cancel', [])->status());
    }

    private function turnOnTwoStep(string $email): string
    {
        $statement = self::pdo()->prepare('SELECT id FROM identities WHERE email = :email');
        $statement->execute(['email' => $email]);
        $identity = $statement->fetchColumn();
        self::assertIsString($identity);
        self::pdo()->prepare("INSERT INTO identity_totp (identity_id, secret_envelope, confirmed_at) VALUES (:id, 'v1.sealed', UTC_TIMESTAMP(6))")->execute(['id' => $identity]);
        self::pdo()->prepare('INSERT INTO identity_recovery_codes (code_hash, identity_id) VALUES (:hash, :id)')->execute(['hash' => hash('sha256', $identity), 'id' => $identity]);

        return $identity;
    }

    private function store(): MysqlMfaResetStore
    {
        $app = AppFactory::create(self::basePath());

        return new MysqlMfaResetStore(Resolve::get($app->container(), Connection::class), Resolve::get($app->container(), Repository::class));
    }

    private function insertReset(string $identity, string $token, bool $due): void
    {
        $times = $due
            ? 'UTC_TIMESTAMP(6) - INTERVAL 26 HOUR, UTC_TIMESTAMP(6) - INTERVAL 25 HOUR, UTC_TIMESTAMP(6) - INTERVAL 1 HOUR'
            : 'UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 24 HOUR';
        self::pdo()->prepare(
            "INSERT INTO mfa_resets (id, identity_id, staff_id, approved_by, checks, reference, created_at, approved_at, effective_at, cancel_token_hash)
             VALUES (:id, :identity, :staff, :approver, 'sign_in_inbox,phone_call', 'TKT-1', {$times}, :hash)",
        )->execute(['id' => bin2hex(random_bytes(16)), 'identity' => $identity, 'staff' => str_repeat('b', 32), 'approver' => str_repeat('c', 32), 'hash' => hash('sha256', $token)]);
    }

    private function signIn(string $email): string
    {
        $response = $this->post('/api/v1/auth/sign-in', ['email' => $email, 'password' => self::PASSWORD]);
        $csrf = self::json($response)['csrf_token'] ?? null;
        self::assertIsString($csrf);
        $this->csrf = $csrf;

        return $this->sessionIdOf($response);
    }

    private function activeCustomer(): string
    {
        $email = self::uniqueEmail();
        self::assertSame(202, $this->post('/api/v1/auth/register', self::form($email))->status());
        self::assertSame(200, $this->post('/api/v1/auth/verify-email', ['token' => $this->queuedToken('verify-email')])->status());

        return $email;
    }

    /** @return array<string, mixed> */
    private static function form(string $email): array
    {
        return ['full_name' => 'Ada Okafor', 'email' => $email, 'phone' => '+2348031234567', 'password' => self::PASSWORD, 'accept_terms' => true];
    }

    private static function uniqueEmail(): string
    {
        return 'ada.' . bin2hex(random_bytes(4)) . '@example.ng';
    }

    private function queuedToken(string $template): string
    {
        $statement = self::pdo()->prepare('SELECT payload FROM email_outbox WHERE template = :template ORDER BY created_at DESC LIMIT 1');
        $statement->execute(['template' => $template]);
        $sealed = $statement->fetchColumn();
        self::assertIsString($sealed);
        $payload = json_decode($this->opener->open($sealed), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload['parameters'] ?? null);
        $token = $payload['parameters']['token'] ?? null;
        self::assertIsString($token);

        return $token;
    }

    private function sessionIdOf(HttpResponse $response): string
    {
        self::assertSame(200, $response->status());

        return substr(explode(';', (string) $response->header('set-cookie'))[0], strlen(SessionCookie::NAME) + 1);
    }

    /** @return array<array-key, mixed> */
    private static function json(HttpResponse $response): array
    {
        $data = json_decode($response->body(), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private static function rowCount(string $sql): int
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
    }

    private static function scalar(string $sql, string $column): string
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        $value = $row[$column] ?? null;
        self::assertIsString($value);

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $server
     */
    private function post(string $path, array $data, ?string $sessionId = null, array $server = []): HttpResponse
    {
        return $this->send('POST', $path, json_encode((object) $data, JSON_THROW_ON_ERROR), $sessionId, $server);
    }

    private function get(string $path, ?string $sessionId): HttpResponse
    {
        return $this->send('GET', $path, '', $sessionId, []);
    }

    /** @param array<string, string> $server */
    private function send(string $method, string $path, string $body, ?string $sessionId, array $server): HttpResponse
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        fwrite($stream, $body);
        rewind($stream);
        $defaults = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $path,
            'HTTP_ORIGIN' => $this->origin,
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => $this->ip,
        ];
        if ($sessionId !== null) {
            $defaults['HTTP_COOKIE'] = SessionCookie::NAME . '=' . $sessionId;
            $defaults['HTTP_X_CSRF_TOKEN'] = $this->csrf;
        }
        $request = (new RequestFactory())->fromGlobals($server + $defaults, [], $stream);

        return (new HttpRuntime(AppFactory::create(self::basePath())))->handle($request);
    }
}
