<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Registrar\ApiCheckRun;
use PaxofiCloud\Application\Registrar\ApiProbeResult;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Registrar\MysqlApiCheckStore;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Migration 0033 and MysqlApiCheckStore on MySQL 8.4 (THREAT-MODEL-DOMAIN-PRICING.md GO-10, GO-T9). */
final class ApiCheckStoreIntegrationTest extends IntegrationTestCase
{
    private MysqlApiCheckStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))
            ->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->store = new MysqlApiCheckStore($connection, $repository, Resolve::get($container, TransactionManager::class));
    }

    public function testStoresAndReadsBackTheNewestCheck(): void
    {
        self::assertNull($this->store->latest('go54'));
        $this->store->save(new ApiCheckRun(str_repeat('a', 32), 'go54', 'cli', new \DateTimeImmutable('2026-12-08T01:00:00Z'), 'credential_invalid', []));
        $newest = new ApiCheckRun(str_repeat('b', 32), 'go54', 'manual', new \DateTimeImmutable('2026-12-08T02:00:00.123456Z'), null, [
            new ApiProbeResult('version', 200, 'ok', 'json', 18, '{version:string}'),
            new ApiProbeResult('credits', 401, 'unauthorised', 'html', 900, null),
            new ApiProbeResult('tlds', 0, 'transport', 'none', 0, null),
            new ApiProbeResult('pricing_register', 200, 'ok', 'json', 2_000_000, str_repeat('x', 3997) . '...'),
        ]);
        $this->store->save($newest);

        $read = $this->store->latest('go54');

        self::assertNotNull($read);
        self::assertEquals($newest, $read);
        self::assertSame(2, $read->ok());
    }

    public function testAFailedCheckKeepsItsReason(): void
    {
        $this->store->save(new ApiCheckRun(str_repeat('c', 32), 'go54', 'manual', new \DateTimeImmutable('2026-12-08T01:00:00Z'), 'unauthorised', []));

        self::assertSame('unauthorised', $this->store->latest('go54')?->failure);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedRows(): iterable
    {
        yield 'done with a reason' => ["INSERT INTO registrar_api_checks VALUES (REPEAT('d', 32), 'go54', 'cli', NOW(6), 'done', 'transport')"];
        yield 'failed without a reason' => ["INSERT INTO registrar_api_checks VALUES (REPEAT('d', 32), 'go54', 'cli', NOW(6), 'failed', NULL)"];
        yield 'unknown provider' => ["INSERT INTO registrar_api_checks VALUES (REPEAT('d', 32), 'other', 'cli', NOW(6), 'done', NULL)"];
        yield 'unknown trigger' => ["INSERT INTO registrar_api_checks VALUES (REPEAT('d', 32), 'go54', 'schedule', NOW(6), 'done', NULL)"];
        yield 'reason with text' => ["INSERT INTO registrar_api_checks VALUES (REPEAT('d', 32), 'go54', 'cli', NOW(6), 'failed', 'Bad key!')"];
        yield 'bad id' => ["INSERT INTO registrar_api_checks VALUES (REPEAT('Z', 32), 'go54', 'cli', NOW(6), 'done', NULL)"];
    }

    #[DataProvider('refusedRows')]
    public function testTheTableRefusesInconsistentChecks(string $sql): void
    {
        $this->expectException(PDOException::class);
        self::pdo()->exec($sql);
    }

    public function testItemsRefuseValuesFreeTextAndUnknownCodes(): void
    {
        self::pdo()->exec("INSERT INTO registrar_api_checks VALUES (REPEAT('e', 32), 'go54', 'cli', NOW(6), 'done', NULL)");
        foreach ([
            "INSERT INTO registrar_api_check_items VALUES (REPEAT('e', 32), 0, 'Version', 200, 'ok', 'json', 1, NULL)",
            "INSERT INTO registrar_api_check_items VALUES (REPEAT('e', 32), 0, 'version', 600, 'ok', 'json', 1, NULL)",
            "INSERT INTO registrar_api_check_items VALUES (REPEAT('e', 32), 0, 'version', 200, 'great', 'json', 1, NULL)",
            "INSERT INTO registrar_api_check_items VALUES (REPEAT('e', 32), 0, 'version', 200, 'ok', 'pdf', 1, NULL)",
            "INSERT INTO registrar_api_check_items VALUES (REPEAT('e', 32), 0, 'version', 200, 'ok', 'json', 1, '')",
            "INSERT INTO registrar_api_check_items VALUES (REPEAT('e', 32), 0, 'version', 200, 'ok', 'json', 1, CONCAT('{a:', CHAR(10), '}'))",
            "INSERT INTO registrar_api_check_items VALUES (REPEAT('e', 32), 20, 'version', 200, 'ok', 'json', 1, NULL)",
            "INSERT INTO registrar_api_check_items VALUES (REPEAT('f', 32), 0, 'version', 200, 'ok', 'json', 1, NULL)",
        ] as $sql) {
            try {
                self::pdo()->exec($sql);
                self::fail('expected the table to refuse: ' . $sql);
            } catch (PDOException) {
            }
        }
        self::pdo()->exec("INSERT INTO registrar_api_check_items VALUES (REPEAT('e', 32), 0, 'version', 200, 'ok', 'json', 18, '{version:string}')");
        $count = self::pdo()->query('SELECT COUNT(*) FROM registrar_api_check_items');
        self::assertNotFalse($count);
        self::assertSame(1, (int) $count->fetchColumn());
    }
}
