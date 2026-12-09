<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Billing\MysqlSellerDetailsStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PDOException;

/** Migration 0037 and MysqlSellerDetailsStore on MySQL 8.4 (THREAT-MODEL-PAYMENTS.md PD-4, PD-10, PT-69). */
final class SellerDetailsStoreIntegrationTest extends IntegrationTestCase
{
    private const string STAFF = 'a1000000000000000000000000000001';

    private MysqlSellerDetailsStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, 'cat@example.test', ?, 'Cat', 'active', NOW(6), ?)")
            ->execute([self::STAFF, hash('sha256', 'cat@example.test'), random_bytes(32)]);
        $this->store = new MysqlSellerDetailsStore($connection, $repository);
    }

    public function testUnsetUntilSavedThenOneRowUpdatedInPlace(): void
    {
        self::assertNull($this->store->current());
        $at = new \DateTimeImmutable('2026-12-09T12:00:00.123456Z');

        $this->store->save(['name' => 'Paxofi Technologies Ltd', 'address' => '12 Example Street|Lagos', 'rc' => '', 'tin' => '12345678-0001', 'vat' => '', 'email' => 'billing@example.test'], self::STAFF, $at);
        $current = $this->store->current();
        self::assertNotNull($current);
        self::assertSame(['Paxofi Technologies Ltd', '12 Example Street|Lagos', '', '12345678-0001', '', 'billing@example.test'], [$current['name'], $current['address'], $current['rc'], $current['tin'], $current['vat'], $current['email']]);
        self::assertNull(self::scalar('SELECT rc_number FROM seller_details'), 'an unset optional value is stored as NULL');

        $this->store->save(['name' => 'Paxofi Technologies Limited', 'address' => 'Lagos', 'rc' => 'RC1', 'tin' => '1', 'vat' => 'V1', 'email' => ''], self::STAFF, $at->modify('+1 hour'));
        $current = $this->store->current();
        self::assertNotNull($current);
        self::assertSame(['Paxofi Technologies Limited', 'RC1', 'V1', ''], [$current['name'], $current['rc'], $current['vat'], $current['email']]);
        self::assertSame('2026-12-09T13:00:00.123456+00:00', $current['updated_at']->format('Y-m-d\TH:i:s.uP'));
        self::assertEquals(1, self::scalar('SELECT COUNT(*) FROM seller_details'));
    }

    private static function scalar(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    public function testTheDatabaseKeepsOneRowAndTheRequiredValues(): void
    {
        $refused = 0;
        foreach ([
            "(2, 'Paxofi', 'Lagos', '1')",
            "(1, '', 'Lagos', '1')",
            "(1, 'Paxofi', '', '1')",
            "(1, 'Paxofi', 'Lagos', '')",
        ] as $values) {
            try {
                self::pdo()->exec('INSERT INTO seller_details (id, legal_name, address, tin, updated_by, updated_at) VALUES '
                    . substr($values, 0, -1) . ", '" . self::STAFF . "', NOW(6))");
            } catch (PDOException) {
                ++$refused;
            }
        }
        self::assertSame(4, $refused);
    }
}
