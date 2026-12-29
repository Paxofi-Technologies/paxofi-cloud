<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Contracts\RedisClient;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldCostList;
use PaxofiCloud\Domain\Registrar\TldName;
use PaxofiCloud\Http\CustomerRoutes;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Extensions\MysqlExtensionSettingsStore;
use PaxofiCloud\Infrastructure\Pricing\MysqlFxRateStore;
use PaxofiCloud\Infrastructure\Registrar\MysqlDomainCostStore;
use PaxofiCloud\Tests\Support\PricingFixtures;
use PaxofiCloud\Tests\Support\TenantIsolationCases;

/**
 * What stands between a stranger, or another website, and every signed-in
 * customer route (THREAT-MODEL-IDENTITY T-21, T-48; docs/engineering/API-CONTRACT.md
 * §2 and §4), through the real router, middleware and session. The routes come
 * from CustomerRoutes, so a new one is covered without a change here.
 */
final class WriteProtectionRouteTest extends SignedInRouteTestCase
{
    /** Answers 204 also to somebody who is signed out already. */
    private const string SIGN_OUT = 'POST /api/v1/auth/sign-out';
    private const array READS_NO_FIELDS = [self::SIGN_OUT, 'POST /api/v1/account/mfa/reset/cancel'];

    public function testNoRouteAnswersWithoutASession(): void
    {
        $alice = $this->session(self::ALICE_ID, self::ALICE);
        $theirs = $this->objects($alice);
        $before = $this->everythingOfAlice($theirs);
        $wrong = [];
        $routes = array_diff(self::signedInRoutes(), [self::SIGN_OUT]);
        foreach ([null, SessionCookie::NAME . '=' . str_repeat('A', strlen($alice->sessionId))] as $cookie) {
            foreach ($routes as $route) {
                $seen = self::seen($this->send($alice, $route, $this->input($route, $theirs), ['HTTP_COOKIE' => $cookie]));
                if ($seen !== '401 not_signed_in') {
                    $wrong[] = $route . ' answers ' . $seen . ($cookie === null ? ' without a cookie' : ' to a made-up session');
                }
            }
        }
        self::assertSame([], $wrong);
        self::assertSame($before, $this->everythingOfAlice($theirs), 'nothing of Alice\'s changed');
    }

    public function testEveryWriteRefusesAForgedRequest(): void
    {
        $alice = $this->session(self::ALICE_ID, self::ALICE);
        $theirs = $this->objects($alice);
        $forged = [
            'no token' => [['HTTP_X_CSRF_TOKEN' => null], '403 csrf_token_invalid'],
            'the token of another session' => [['HTTP_X_CSRF_TOKEN' => $this->session($this->malloryId, $this->mallory)->csrfToken], '403 csrf_token_invalid'],
            'no origin' => [['HTTP_ORIGIN' => null], '403 origin_not_allowed'],
            'another website' => [['HTTP_ORIGIN' => 'https://evil.example.test'], '403 origin_not_allowed'],
            'a web form' => [['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], '415 json_required'],
        ];
        $before = $this->everythingOfAlice($theirs);
        $wrong = [];
        foreach (self::writes() as $route) {
            foreach ($forged as $name => [$changed, $expected]) {
                $seen = self::seen($this->send($alice, $route, $this->input($route, $theirs), $changed));
                if ($seen !== $expected) {
                    $wrong[] = $route . ' with ' . $name . ' answers ' . $seen;
                }
            }
        }
        self::assertSame([], $wrong);
        self::assertSame($before, $this->everythingOfAlice($theirs), 'nothing of Alice\'s changed');
    }

    /** The same request without the extra field gets another answer, so the field is what was refused. */
    public function testEveryWriteRefusesAFieldItDoesNotKnow(): void
    {
        $alice = $this->session(self::ALICE_ID, self::ALICE);
        $theirs = $this->objects($alice);
        $before = $this->everythingOfAlice($theirs);
        $routes = array_diff(self::writes(), self::READS_NO_FIELDS);
        $wrong = [];
        $refused = [];
        foreach ($routes as $route) {
            $response = $this->send($alice, $route, $this->input($route, $theirs) + ['amount_due' => 1]);
            $refused[$route] = self::words($response);
            if (!in_array(self::seen($response), ['400 malformed_request', '422 validation_failed', '422 invalid'], true)) {
                $wrong[] = $route . ' answers ' . self::seen($response);
            }
        }
        self::assertSame([], $wrong);
        self::assertSame($before, $this->everythingOfAlice($theirs), 'nothing of Alice\'s changed');

        foreach ($routes as $route) {
            if (self::words($this->send($alice, $route, $this->input($route, $theirs))) === $refused[$route]) {
                $wrong[] = $route . ' gives the same answer without the field';
            }
        }
        self::assertSame([], $wrong);
    }

    public function testTheSameOrderOrPaymentSentTwiceIsMadeOnce(): void
    {
        $alice = $this->session(self::ALICE_ID, self::ALICE);
        $theirs = $this->objects($alice);
        $this->openForBusiness();
        /** Route => what a second, different request changes, and the table that must gain one row. */
        $routes = [
            'POST /api/v1/payments' => [['gateway' => 'flutterwave'], 'payment_attempts'],
            'POST /api/v1/checkout/orders' => [['review_id' => str_repeat('0', 32)], 'orders'],
            'POST /api/v1/credit/top-ups' => [['amount' => 600_000], 'payment_attempts'],
            'POST /api/v1/domains/renewal' => [['domain_id' => str_repeat('0', 32)], 'orders'],
            'POST /api/v1/domains/transfer-in' => [['domain' => 'fresh-name-two.com'], 'orders'],
        ];
        $wrong = [];
        $redis = Resolve::get(AppFactory::create(self::basePath())->container(), RedisClient::class);
        foreach ($routes as $route => [$other, $table]) {
            // Each route starts with its whole hourly allowance.
            foreach (['checkout:order:', 'payments:start:'] as $limit) {
                $redis->delete('pc:ratelimit:' . $limit . hash('sha256', self::ALICE));
            }
            $input = $this->input($route, $theirs);
            if (isset($input['accept_terms'])) {
                $input['accept_terms'] = true;
            }
            $key = ['HTTP_IDEMPOTENCY_KEY' => bin2hex(random_bytes(16))];
            $rows = self::rowsIn($table);
            foreach (['no key' => null, 'a short key' => 'abc'] as $name => $bad) {
                $seen = self::seen($this->send($alice, $route, $input, ['HTTP_IDEMPOTENCY_KEY' => $bad]));
                if ($seen !== '400 idempotency_key_invalid') {
                    $wrong[] = $route . ' with ' . $name . ' answers ' . $seen;
                }
            }
            $first = $this->send($alice, $route, $input, $key);
            $second = $this->send($alice, $route, $input, $key);
            $changed = self::seen($this->send($alice, $route, [...$input, ...$other], $key));
            if ($first->status() !== 201 || $second->status() !== 200 || $first->body() !== $second->body()) {
                $wrong[] = $route . ' answers ' . $first->status() . ' ' . $first->body() . ' and then ' . $second->status() . ' ' . $second->body();
            }
            if ($changed !== '409 idempotency_key_reused') {
                $wrong[] = $route . ' with the key of another request answers ' . $changed;
            }
            if (self::rowsIn($table) !== $rows + 1) {
                $wrong[] = $route . ' made ' . (self::rowsIn($table) - $rows) . ' rows in ' . $table;
            }
        }
        self::assertSame([], $wrong);
    }

    /** Two gateways, top-ups on, today's exchange rate and a registrar that sells, renews and takes in .com. */
    private function openForBusiness(): void
    {
        putenv('CREDENTIAL_INTAKE_PUBLIC_KEY=' . base64_encode(sodium_crypto_box_publickey(sodium_crypto_box_keypair())));
        foreach (['paystack-dev' => 'paystack', 'flutterwave-dev' => 'flutterwave'] as $id => $gateway) {
            self::pdo()->prepare("INSERT INTO payment_gateway_credentials (id, provider, environment, access_level, envelope, key_id, review_due_on) VALUES (?, ?, 'dev', 'read-write', 'x', 'k1', '2027-10-01')")
                ->execute([$id, $gateway]);
        }
        self::pdo()->exec("UPDATE operating_switches SET is_on = 1, order_level = IF(order_level IS NULL, NULL, 'on')");
        self::pdo()->exec("INSERT INTO operating_switches (switch_key, scope, is_on, changed_at, changed_by) VALUES ('top_up', '', 1, NOW(6), 'test'), ('transfers_in', 'domainnameapi', 1, NOW(6), 'test')
            ON DUPLICATE KEY UPDATE is_on = 1");
        $container = AppFactory::create(self::basePath())->container();
        [$connection, $repository, $transactions] = [Resolve::get($container, Connection::class), Resolve::get($container, Repository::class), Resolve::get($container, TransactionManager::class)];
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        (new MysqlFxRateStore($connection, $repository, $transactions))->record(PricingFixtures::rates(), FxRateVerdict::Accepted, $now);
        // Round illustrative numbers.
        (new MysqlExtensionSettingsStore($connection, $repository))->savePricing(new DomainPricingSettings(new Markup(1000), new BasisPoints(500), new RoundingStep(1), new RoundingStep(100)), self::STAFF, $now);
        $usd = CostCurrency::USD;
        $com = new TldCost(new TldName('com'), CostAmount::ofMinor($usd, 1000), CostAmount::ofMinor($usd, 1100), CostAmount::ofMinor($usd, 1000), CostAmount::ofMinor($usd, 8000), 1, 10, 'active');
        (new MysqlDomainCostStore($connection, $repository, $transactions))->saveSnapshot('domainnameapi', new TldCostList([$com], [], 'live'), null, $now);
    }

    protected function tearDown(): void
    {
        putenv('CREDENTIAL_INTAKE_PUBLIC_KEY');
        parent::tearDown();
    }

    /** @return list<string> */
    private static function signedInRoutes(): array
    {
        $routes = array_keys(array_filter(CustomerRoutes::RULES, static fn (string $rule): bool => $rule !== CustomerRoutes::PUBLIC));
        self::assertGreaterThan(70, count($routes));

        return $routes;
    }

    /** @return list<string> */
    private static function writes(): array
    {
        return array_values(array_filter(self::signedInRoutes(), static fn (string $route): bool => str_starts_with($route, 'POST ')));
    }

    /**
     * @param array<string, string> $theirs
     * @return array<string, mixed>
     */
    private function input(string $route, array $theirs): array
    {
        return $this->fill(TenantIsolationCases::NAMES_AN_OBJECT[$route] ?? self::REQUESTS[$route] ?? [], $theirs);
    }

    private static function rowsIn(string $table): int
    {
        $rows = self::rows('SELECT COUNT(*) AS n FROM `' . $table . '`');

        return (int) (is_numeric($rows[0]['n'] ?? null) ? $rows[0]['n'] : -1);
    }

    /** The body without the request's own ID. */
    private static function words(HttpResponse $response): string
    {
        return (string) preg_replace('/"request_id":"[^"]*"/', '', $response->body());
    }

    /** Such as "403 csrf_token_invalid". */
    private static function seen(HttpResponse $response): string
    {
        $body = json_decode($response->body(), true);

        return trim($response->status() . ' ' . (is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : ''));
    }
}
