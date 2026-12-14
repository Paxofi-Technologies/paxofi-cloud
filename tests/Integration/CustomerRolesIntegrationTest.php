<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Identity\CustomerPermission;
use PaxofiCloud\Domain\Identity\CustomerRole;
use PaxofiCloud\Infrastructure\Billing\MysqlBillingStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Identity\MysqlAccountRoles;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;

/** THREAT-MODEL-IDENTITY §6.33, T-68: the role is read from account_members on MySQL 8.4. */
final class CustomerRolesIntegrationTest extends IntegrationTestCase
{
    private const string ACCOUNT = 'c1000000000000000000000000000001';
    private const string OTHER_ACCOUNT = 'c1000000000000000000000000000002';

    private MysqlAccountRoles $roles;
    private MysqlBillingStore $billing;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $pdo = self::pdo();
        foreach ([self::ACCOUNT, self::OTHER_ACCOUNT] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'business', 'Test')")->execute([$account]);
        }
        foreach (CustomerRole::cases() as $i => $role) {
            $identity = self::identity($i);
            $email = $role->value . '@example.test';
            $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
                VALUES (?, ?, ?, 'Member', '+2348000000000', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))")
                ->execute([$identity, $email, hash('sha256', $email)]);
            $pdo->prepare('INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, ?)')->execute([self::ACCOUNT, $identity, $role->value]);
        }
        $this->roles = new MysqlAccountRoles($repository);
        $this->billing = new MysqlBillingStore($connection, $repository);
    }

    private static function identity(int $i): string
    {
        return sprintf('c2%030d', $i);
    }

    public function testEachMemberHasTheStoredRole(): void
    {
        foreach (CustomerRole::cases() as $i => $role) {
            self::assertSame($role, $this->roles->roleOf(self::ACCOUNT, self::identity($i)));
        }
    }

    public function testAMemberOfOneAccountHasNoRoleInAnother(): void
    {
        self::assertNull($this->roles->roleOf(self::OTHER_ACCOUNT, self::identity(0)));
        self::assertNull($this->roles->roleOf(self::ACCOUNT, sprintf('c3%030d', 0)));
    }

    public function testAChangedOrRemovedRoleAppliesOnTheNextRead(): void
    {
        $owner = self::identity(0);
        self::assertTrue($this->billing->may($owner, self::ACCOUNT, CustomerPermission::BillingDetails));
        self::pdo()->prepare("UPDATE account_members SET role = 'read_only' WHERE identity_id = ?")->execute([$owner]);
        self::assertSame(CustomerRole::ReadOnly, $this->roles->roleOf(self::ACCOUNT, $owner));
        self::assertFalse($this->billing->may($owner, self::ACCOUNT, CustomerPermission::BillingDetails));
        self::pdo()->prepare('DELETE FROM account_members WHERE identity_id = ?')->execute([$owner]);
        self::assertNull($this->roles->roleOf(self::ACCOUNT, $owner));
    }

    public function testTheBillingStoreAsksTheSameMatrix(): void
    {
        foreach (CustomerRole::cases() as $i => $role) {
            foreach (CustomerPermission::cases() as $permission) {
                self::assertSame($role->can($permission), $this->billing->may(self::identity($i), self::ACCOUNT, $permission), $role->value . ' ' . $permission->value);
            }
        }
    }
}
