<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\StaffPrincipal;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\Controllers\Admin\AdminNotificationsController;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Email\MysqlEmailRetention;
use PaxofiCloud\Infrastructure\Email\OutboxSealer;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;

/** THREAT-MODEL-NOTIFICATIONS.md NB-9 (N-8) on MySQL, through the real outbox and the console's controller. */
final class StaffNoticesIntegrationTest extends IntegrationTestCase
{
    private const string ADA = 'a1000000000000000000000000000000';
    private const string BOLA = 'b1000000000000000000000000000000';

    private EmailOutbox $outbox;
    private AdminNotificationsController $bell;
    private MysqlEmailRetention $retention;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        putenv('EMAIL_OUTBOX_PUBLIC_KEY=' . OutboxSealer::generateKeyPair()['public']);
        $container = AppFactory::create(self::basePath())->container();
        $connection = Resolve::get($container, Connection::class);
        $repository = Resolve::get($container, Repository::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        foreach ([self::ADA => 'ada@example.test', self::BOLA => 'bola@example.test'] as $id => $email) {
            self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, ?, ?, 'Member', 'active', NOW(6), ?)")
                ->execute([$id, $email, hash('sha256', $email), random_bytes(32)]);
        }
        $this->outbox = Resolve::get($container, EmailOutbox::class);
        $this->bell = Resolve::get($container, AdminNotificationsController::class);
        $this->retention = new MysqlEmailRetention($connection, $repository);
    }

    protected function tearDown(): void
    {
        putenv('EMAIL_OUTBOX_PUBLIC_KEY');
        parent::tearDown();
    }

    public function testAMemberSeesOnlyTheirOwnAlertsAndLosesThemWithTheRole(): void
    {
        $this->serviceRecovered('ada@example.test');
        $this->ownSignInChanged('ada@example.test');
        $this->serviceRecovered('bola@example.test');

        $ada = $this->list(self::ADA, StaffRole::ProvisioningOperator);
        self::assertSame([2, ['account', 'service-status']], [$ada['unread'], array_column($ada['notifications'], 'area')]);

        // The role is gone: the alert, its count and marking it go too; news about their own sign-in stays.
        $support = $this->list(self::ADA, StaffRole::Support);
        self::assertSame([1, ['account']], [$support['unread'], array_column($support['notifications'], 'area')]);
        $hidden = $ada['notifications'][1]['id'];
        self::assertSame(404, $this->mark(self::ADA, ['id' => $hidden], StaffRole::Support)->status());
        self::assertSame(404, $this->mark(self::BOLA, ['id' => $hidden], StaffRole::ProvisioningOperator)->status(), "another member's notice");
        self::assertSame(200, $this->mark(self::ADA, ['id' => $support['notifications'][0]['id'], 'older' => true], StaffRole::Support)->status());
        self::assertSame(1, $this->list(self::ADA, StaffRole::ProvisioningOperator)['unread'], 'marking all never touches what the member could not see');

        self::assertSame(400, $this->mark(self::ADA, ['id' => $hidden, 'staff_id' => self::BOLA], StaffRole::ProvisioningOperator)->status());
        self::assertSame(200, $this->mark(self::ADA, ['id' => $hidden], StaffRole::ProvisioningOperator)->status());
        self::assertSame(0, $this->list(self::ADA, StaffRole::ProvisioningOperator)['unread']);
        self::assertSame(1, $this->list(self::BOLA, StaffRole::ProvisioningOperator)['unread']);
    }

    public function testADisabledMemberGetsNoneAndOldOnesAreDeleted(): void
    {
        self::pdo()->exec("UPDATE staff_members SET status = 'disabled' WHERE id = '" . self::BOLA . "'");
        $this->serviceRecovered('ada@example.test');
        $this->serviceRecovered('bola@example.test');
        self::assertSame(2, self::rowsIn('email_outbox'), 'the email goes either way');
        self::assertSame(1, self::rowsIn('staff_notices'));

        self::pdo()->exec("UPDATE staff_notices SET created_at = '2020-01-01 00:00:00'");
        self::assertSame(['notifications' => [], 'unread' => 0], $this->list(self::ADA, StaffRole::SecurityAdmin));
        self::assertSame(1, $this->retention->deleteNoticesBefore(new \DateTimeImmutable('-90 days'))->rows);
        self::assertSame(0, self::rowsIn('staff_notices'));
    }

    private function serviceRecovered(string $email): void
    {
        $this->outbox->enqueue(new EmailAddress($email), EmailTemplates::SERVICE_RECOVERED, ['name' => 'Member', 'service' => 'brevo', 'since' => '2027-01-02T10:00:00Z', 'time' => '2027-01-02T10:45:00Z']);
    }

    private function ownSignInChanged(string $email): void
    {
        usleep(2000);
        $this->outbox->enqueue(new EmailAddress($email), EmailTemplates::STAFF_SECURITY_CHANGE, ['name' => 'Member', 'change' => 'other_sessions_revoked', 'device' => 'Chrome 146 on Windows (desktop)', 'location' => 'Lagos, Nigeria', 'ip' => '198.51.100.7', 'time' => '2027-01-02T10:45:00Z']);
    }

    /** @return array{notifications: list<array{id: string, area: string}>, unread: int} */
    private function list(string $staffId, StaffRole $role): array
    {
        $response = $this->bell->list(new Request('GET', '/admin-api/v1/notifications', [], ''), new AdminContext(null, new StaffPrincipal($staffId, [$role])));
        self::assertSame(200, $response->status());

        /** @var array{notifications: list<array{id: string, area: string}>, unread: int} $data */
        $data = json_decode($response->body(), true, 8, JSON_THROW_ON_ERROR);

        return $data;
    }

    /** @param array<string, mixed> $body */
    private function mark(string $staffId, array $body, StaffRole $role): HttpResponse
    {
        return $this->bell->read(
            new Request('POST', '/admin-api/v1/notifications/read', ['content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR)),
            new AdminContext(null, new StaffPrincipal($staffId, [$role])),
        );
    }

    /** @param 'email_outbox'|'staff_notices' $table */
    private static function rowsIn(string $table): int
    {
        $rows = self::pdo()->query($table === 'email_outbox' ? 'SELECT COUNT(*) FROM email_outbox' : 'SELECT COUNT(*) FROM staff_notices');
        self::assertNotFalse($rows);

        return (int) $rows->fetchColumn();
    }
}
