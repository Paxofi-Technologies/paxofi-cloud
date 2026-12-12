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
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;

/**
 * Customer password reset through the real HTTP stack, MySQL 8.4 and Redis 7
 * (SRS IAM-012; threat model D-2, D-7, D-8, T-25..T-27).
 */
final class PasswordResetIntegrationTest extends IntegrationTestCase
{
    private const string PASSWORD = 'Sup3r secret passphrase';
    private const string NEW_PASSWORD = 'A brand new passphrase';

    private OutboxSealer $opener;
    private string $origin;
    private string $ip;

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

    public function testResetSetsTheNewPasswordEndsSessionsAndTheLinkWorksOnce(): void
    {
        $email = $this->activeCustomer();
        $before = $this->sessionIdOf($this->post('/api/v1/auth/sign-in', ['email' => $email, 'password' => self::PASSWORD]));
        self::assertSame(200, $this->get('/api/v1/auth/session', $before)->status());

        $requested = $this->post('/api/v1/auth/password-reset/request', ['email' => $email]);
        self::assertSame(202, $requested->status());
        self::assertSame('{"status":"check_your_email"}', $requested->body());
        $token = $this->queuedToken('password-reset');
        self::assertSame(hash('sha256', $token), self::scalar('SELECT token_hash FROM password_reset_tokens WHERE used_at IS NULL', 'token_hash'), 'D-2');

        $reset = $this->post('/api/v1/auth/password-reset', ['token' => $token, 'password' => self::NEW_PASSWORD]);
        self::assertSame(200, $reset->status());
        self::assertSame('no-store', $reset->header('cache-control'));
        self::assertNull($reset->header('set-cookie'), 'D-8: a reset signs nobody in');

        self::assertTrue(password_verify(self::NEW_PASSWORD, self::scalar('SELECT password_hash FROM identities', 'password_hash')));
        self::assertSame(401, $this->get('/api/v1/auth/session', $before)->status(), 'the old session ended');
        self::assertSame(400, $this->post('/api/v1/auth/password-reset', ['token' => $token, 'password' => 'Yet another passphrase'])->status(), 'single use');
        self::assertSame(401, $this->post('/api/v1/auth/sign-in', ['email' => $email, 'password' => self::PASSWORD])->status());
        self::assertSame(200, $this->post('/api/v1/auth/sign-in', ['email' => $email, 'password' => self::NEW_PASSWORD])->status());
        self::assertSame(1, self::rowCount("SELECT COUNT(*) AS n FROM email_outbox WHERE template = 'security-change'"), 'the owner is told');
        self::assertSame(1, self::rowCount("SELECT COUNT(*) AS n FROM audit_events WHERE event_type = 'identity.password_reset'"));
    }

    public function testUnknownAndPendingAddressesGetTheSameAnswerAndNoLink(): void
    {
        $pending = self::uniqueEmail();
        self::assertSame(202, $this->post('/api/v1/auth/register', self::form($pending))->status());

        $unknown = $this->post('/api/v1/auth/password-reset/request', ['email' => self::uniqueEmail()]);
        $notConfirmed = $this->post('/api/v1/auth/password-reset/request', ['email' => $pending]);

        foreach ([$unknown, $notConfirmed] as $response) {
            self::assertSame(202, $response->status());
            self::assertSame('{"status":"check_your_email"}', $response->body());
        }
        self::assertSame(0, self::rowCount('SELECT COUNT(*) AS n FROM password_reset_tokens'));
        self::assertSame(0, self::rowCount("SELECT COUNT(*) AS n FROM email_outbox WHERE template = 'password-reset'"));
    }

    public function testAnExpiredLinkIsRefusedLikeAnUnknownOne(): void
    {
        $email = $this->activeCustomer();
        $this->post('/api/v1/auth/password-reset/request', ['email' => $email]);
        $token = $this->queuedToken('password-reset');
        self::pdo()->exec('UPDATE password_reset_tokens SET expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND');

        $expired = $this->post('/api/v1/auth/password-reset', ['token' => $token, 'password' => self::NEW_PASSWORD]);
        $unknown = $this->post('/api/v1/auth/password-reset', ['token' => str_repeat('a', 43), 'password' => self::NEW_PASSWORD]);

        foreach ([$expired, $unknown] as $response) {
            self::assertSame(400, $response->status());
            self::assertSame('reset_link_invalid', self::json($response)['code'] ?? null);
        }
        self::assertTrue(password_verify(self::PASSWORD, self::scalar('SELECT password_hash FROM identities', 'password_hash')));
    }

    public function testBadInputGetsFieldCodesAndCrossOriginWritesAreRefused(): void
    {
        $short = $this->post('/api/v1/auth/password-reset', ['token' => str_repeat('a', 43), 'password' => 'short']);
        self::assertSame(422, $short->status());
        self::assertSame(['password' => 'too_short'], self::json($short)['errors'] ?? null);
        self::assertSame(422, $this->post('/api/v1/auth/password-reset/request', ['email' => 'x@example.ng', 'role' => 'admin'])->status());
        self::assertSame(403, $this->post('/api/v1/auth/password-reset/request', ['email' => 'x@example.ng'], null, ['HTTP_ORIGIN' => 'https://evil.example'])->status());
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
        }
        $request = (new RequestFactory())->fromGlobals($server + $defaults, [], $stream);

        return (new HttpRuntime(AppFactory::create(self::basePath())))->handle($request);
    }
}
