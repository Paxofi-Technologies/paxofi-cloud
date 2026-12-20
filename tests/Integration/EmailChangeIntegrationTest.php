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
 * Change of sign-in email through the real HTTP stack, MySQL 8.4 and Redis 7
 * (SRS IAM-015; THREAT-MODEL-IDENTITY §6.34, T-70..T-75).
 */
final class EmailChangeIntegrationTest extends IntegrationTestCase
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

    public function testConfirmMovesTheAddressAndUndoRestoresItAndEndsSessions(): void
    {
        $email = $this->activeCustomer();
        $session = $this->signIn($email);
        $new = self::uniqueEmail();

        $asked = $this->post('/api/v1/account/email', ['email' => $new, 'password' => self::PASSWORD], $session);
        self::assertSame(202, $asked->status());
        self::assertSame('{"status":"check_new_email"}', $asked->body());
        self::assertSame(1, self::rowCount("SELECT COUNT(*) AS n FROM email_outbox WHERE template = 'security-change'"), 'the current address is told at once');
        $token = $this->queuedToken('email-change-confirm');
        self::assertSame(hash('sha256', $token), self::scalar('SELECT token_hash FROM email_change_requests WHERE used_at IS NULL', 'token_hash'), 'D-2');

        self::assertSame(200, $this->post('/api/v1/auth/email-change/confirm', ['token' => $token])->status());
        self::assertSame($new, self::scalar('SELECT email FROM identities', 'email'));
        self::assertSame(200, $this->get('/api/v1/auth/session', $session)->status(), 'sessions are kept on confirm');
        self::assertSame(400, $this->post('/api/v1/auth/email-change/confirm', ['token' => $token])->status(), 'single use');

        // T-72: the old address cannot be registered while the undo link works.
        self::assertSame(202, $this->post('/api/v1/auth/register', self::form($email))->status());
        self::assertSame(1, self::rowCount('SELECT COUNT(*) AS n FROM identities'));

        $undo = $this->queuedToken('email-changed');
        self::assertSame(200, $this->post('/api/v1/auth/email-change/revert', ['token' => $undo])->status());
        self::assertSame($email, self::scalar('SELECT email FROM identities', 'email'));
        self::assertSame(401, $this->get('/api/v1/auth/session', $session)->status(), 'every session ended');
        self::assertSame(401, $this->post('/api/v1/auth/sign-in', ['email' => $email, 'password' => self::PASSWORD])->status(), 'the password no longer works');
        self::assertSame(1, self::rowCount("SELECT COUNT(*) AS n FROM audit_events WHERE event_type = 'identity.email_change_reverted'"));
    }

    public function testATakenAddressGetsTheSameAnswerAndNoLink(): void
    {
        $other = $this->activeCustomer();
        $session = $this->signIn($this->activeCustomer());

        $asked = $this->post('/api/v1/account/email', ['email' => $other, 'password' => self::PASSWORD], $session);

        self::assertSame(202, $asked->status());
        self::assertSame('{"status":"check_new_email"}', $asked->body());
        self::assertSame(0, self::rowCount('SELECT COUNT(*) AS n FROM email_change_requests'));
        self::assertSame(0, self::rowCount("SELECT COUNT(*) AS n FROM email_outbox WHERE template = 'email-change-confirm'"));
    }

    public function testTheRequestNeedsTheSessionTheCsrfTokenAndThePassword(): void
    {
        $session = $this->signIn($this->activeCustomer());

        self::assertSame(401, $this->post('/api/v1/account/email', ['email' => self::uniqueEmail(), 'password' => self::PASSWORD])->status());
        $wrong = $this->post('/api/v1/account/email', ['email' => self::uniqueEmail(), 'password' => 'not the password'], $session);
        self::assertSame(422, $wrong->status());
        self::assertSame(['password' => 'incorrect'], self::json($wrong)['errors'] ?? null);
        $csrf = $this->csrf;
        $this->csrf = str_repeat('A', 43);
        self::assertSame(403, $this->post('/api/v1/account/email', ['email' => self::uniqueEmail(), 'password' => self::PASSWORD], $session)->status());
        $this->csrf = $csrf;
        self::assertSame(400, $this->post('/api/v1/auth/email-change/revert', ['token' => str_repeat('a', 43)])->status());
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
