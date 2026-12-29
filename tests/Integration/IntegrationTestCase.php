<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Runs only when PAXOFICLOUD_INTEGRATION=1 and real MySQL/Redis are provided
 * through DB_DSN, DB_USERNAME, DB_PASSWORD and REDIS_HOST (CI job
 * "Integration (MySQL 8.4, Redis 7)"). Never point this at a shared database:
 * it drops every table in it.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('PAXOFICLOUD_INTEGRATION') !== '1') {
            self::markTestSkipped('Set PAXOFICLOUD_INTEGRATION=1 with MySQL and Redis to run integration tests.');
        }
        // No live calls to the breached-password API from tests (unit tests cover it).
        if (getenv('BREACHED_PASSWORD_CHECK') === false) {
            putenv('BREACHED_PASSWORD_CHECK=off');
        }
        // Fixed, test-only MFA keys (§6.13) unless the run provides its own.
        if (getenv('MFA_RECOVERY_KEY') === false) {
            putenv('MFA_SECRET_KEYS=t1:' . base64_encode(str_repeat("\x11", 32)));
            putenv('MFA_SECRET_ACTIVE_KEY=t1');
            putenv('MFA_RECOVERY_KEY=' . base64_encode(str_repeat("\x22", 32)));
        }
        // Fixed, test-only contact key (provisioning PV-390) unless the run provides its own.
        if (getenv('CONTACT_DATA_KEYS') === false) {
            putenv('CONTACT_DATA_KEYS=t1:' . base64_encode(str_repeat("\x33", 32)));
            putenv('CONTACT_DATA_ACTIVE_KEY=t1');
        }
    }

    protected static function env(string $key): string
    {
        $value = getenv($key);
        self::assertIsString($value, $key . ' must be set for integration tests');

        return $value;
    }

    protected static function pdo(): PDO
    {
        return new PDO(self::env('DB_DSN'), self::env('DB_USERNAME'), self::env('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    /** The database as a full migration run leaves it: every table, and only the rows migrations add. */
    protected static function resetDatabase(): void
    {
        FreshSchema::restore(self::pdo(), static function (): void {
            $container = AppFactory::create(self::basePath())->container();
            $repository = Resolve::get($container, Repository::class);
            (new Migrator(Resolve::get($container, Connection::class), $repository, new MysqlAdvisoryLock($repository)))
                ->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        });
    }

    /** No tables at all, for tests that run migrations themselves. */
    protected static function emptyDatabase(): void
    {
        FreshSchema::empty(self::pdo());
    }

    protected static function basePath(): string
    {
        return dirname(__DIR__, 2);
    }
}
