<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Domains\RegistrarCheck;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Cli\Console;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Extensions\MysqlExtensionSettingsStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Providers\CliProvider;
use PaxofiCloud\Infrastructure\Providers\CommerceProvider;
use PaxofiCloud\Infrastructure\Registrar\MysqlDomainCostStore;
use PaxofiCloud\Infrastructure\Secrets\SealedBox;
use PaxofiCloud\Tests\Support\PricingFixtures;
use PaxofiCloud\Tests\Support\ScriptedPriceFeed;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use Paxofi\Core\CLI\CommandRegistry;
use Paxofi\Core\CLI\CommandRunner;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\RedisClient;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;

/**
 * Checkout while the default name check is down, through the real provider
 * worker command, MySQL and Redis (THREAT-MODEL-COMMERCE.md CD-31, C-51, C-52).
 * Outside production the backups' own checks are simulated.
 */
final class CheckoutOutageIntegrationTest extends IntegrationTestCase
{
    private const string STAFF = 'a1000000000000000000000000000001';
    private const string FREE = 'simulate-check-down-free.com';
    private const string NIGERIAN = 'simulate-check-down-free.com.ng';

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
    }

    public function testTheWorkerAsksABackupOnlyWhenItCouldDeliver(): void
    {
        $container = AppFactory::create(self::basePath())->container();
        $connection = Resolve::get($container, Connection::class);
        $repository = Resolve::get($container, Repository::class);
        $redis = Resolve::get($container, RedisClient::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, 'cat@example.test', ?, 'Cat', 'active', NOW(6), ?)")
            ->execute([self::STAFF, hash('sha256', 'cat@example.test'), random_bytes(32)]);
        $now = new \DateTimeImmutable();
        $costs = new MysqlDomainCostStore($connection, $repository, Resolve::get($container, TransactionManager::class));
        (new MysqlExtensionSettingsStore($connection, $repository))->savePricing(new DomainPricingSettings(new Markup(2000), new BasisPoints(1000), new RoundingStep(1), new RoundingStep(5000)), self::STAFF, $now);
        Resolve::get($container, FxRateStore::class)->record(PricingFixtures::rates('1500'), FxRateVerdict::Accepted, $now);
        $costs->saveSnapshot('domainnameapi', ScriptedPriceFeed::list(['com' => 1000]), null, $now);
        $costs->saveSnapshot('go54', ScriptedPriceFeed::list(['com.ng' => 900]), null, $now);
        $costs->saveSnapshot('namecheap', ScriptedPriceFeed::list(['com' => 5000]), null, $now);

        $web = new RegistrarCheck(CommerceProvider::extensionQuotes($container), $redis, new ScriptedRateLimiter());
        foreach (['', '-check', '-register', '-checkout'] as $operation) {
            foreach (['domainnameapi', 'namecheap'] as $registrar) {
                foreach (['open', 'failures', 'probe', 'level'] as $key) {
                    $redis->delete('pc:circuit:registrar:' . $registrar . $operation . ':' . $key);
                }
            }
        }

        [$dear] = $web->queueForCheckout([self::FREE, self::NIGERIAN], Currency::NGN);
        $this->runWorker();
        self::assertSame([self::FREE => 'try_later', self::NIGERIAN => 'try_later'], array_column($web->result($dear)['results'], 'status', 'domain'), 'Namecheap would lose money, go54 is not connected');

        $costs->saveSnapshot('namecheap', ScriptedPriceFeed::list(['com' => 1100]), null, $now->modify('+1 second'));
        [$fine] = $web->queueForCheckout([self::FREE], Currency::NGN);
        $this->runWorker();
        self::assertSame([self::FREE => 'available'], array_column($web->result($fine)['results'], 'status', 'domain'));
        self::assertNull($redis->get('pc:circuit:registrar:domainnameapi:failures'), 'C-54: the breaker of paid registrations is untouched');
    }

    /** The provider worker's own command, wired as in bin/paxoficloud. */
    private function runWorker(): void
    {
        $keys = SealedBox::generateKeyPair();
        $settings = [
            'CREDENTIAL_INTAKE_PUBLIC_KEY' => $keys['public'],
            'CREDENTIAL_INTAKE_SECRET_KEY' => $keys['secret'],
            'EMAIL_OUTBOX_PUBLIC_KEY' => $keys['public'],
            'PROVIDER_CREDENTIAL_KEYS' => 't1:' . base64_encode(str_repeat("\x33", 32)),
            'PROVIDER_CREDENTIAL_ACTIVE_KEY' => 't1',
        ];
        $before = [];
        foreach ($settings as $name => $value) {
            $before[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
        $log = fopen('php://memory', 'w+');
        self::assertIsResource($log);
        try {
            $registry = Resolve::get(AppFactory::create(self::basePath(), [new CliProvider(new Console($log, $log))])->container(), CommandRegistry::class);
            $exit = (new CommandRunner($registry))->run('providers:work', ['--max-seconds=2']);
        } finally {
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
        rewind($log);
        $output = (string) stream_get_contents($log);
        self::assertSame(0, $exit, $output);
        self::assertStringNotContainsString('availability check failed', $output);
    }
}
