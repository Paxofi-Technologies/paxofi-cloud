<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Hosting\CustomerHosting;
use PaxofiCloud\Application\Hosting\HostingComeback;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Hosting\StopCause;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingOpeningStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingReadingStore;
use PaxofiCloud\Infrastructure\Hosting\SodiumHostingLinks;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\RecordingLock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;

/** The days after hosting ended, keeping it longer and getting it back, on MySQL (migration 0090; THREAT-MODEL-HOSTING.md HO-82, HO-84, HO-85; H-38, H-40). */
final class HostingClosureIntegrationTest extends HostingSuspensionTestCase
{
    private const int TOTAL = 2_687_500;
    private const string BOB_ID = 'c2000000000000000000000000000002';

    private CustomerHosting $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $container = AppFactory::create(self::basePath())->container();
        [$connection, $repository] = [Resolve::get($container, Connection::class), Resolve::get($container, Repository::class)];
        $this->customer = new CustomerHosting(
            $this->services,
            new MysqlHostingOpeningStore($connection, $repository),
            new SodiumHostingLinks(),
            new ScriptedRateLimiter(),
            AuditFixtures::trail(),
            $this->clock,
            new MysqlHostingReadingStore($connection, $repository),
            new MysqlDomainPrivacyStore($connection, $repository, Resolve::get($container, TransactionManager::class)),
        );
        self::pdo()->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'bob@example.test', ?, 'Bob', '+2348000000001', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))")->execute([self::BOB_ID, hash('sha256', 'bob@example.test')]);
        self::pdo()->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([self::BOB, self::BOB_ID]);
    }

    /** Hosting that was not renewed; it ended on 1 Dec 2027. */
    private function ended(): string
    {
        $id = $this->hosted(self::DOMAIN);
        self::pdo()->exec("UPDATE hosting_services SET renew = 0 WHERE id = '{$id}'");
        $this->days(365);
        $this->stop();
        self::assertSame(['terminated', 'Not renewed', '2027-12-01'], $this->now($id));

        return $id;
    }

    private function comeback(): HostingComeback
    {
        return new HostingComeback($this->closures, $this->renewals, $this->renewalInvoices(), $this->billing, new RecordingLock(), new ScriptedRateLimiter(), AuditFixtures::trail(), $this->clock);
    }

    /** @param array<string, mixed> $input */
    private function ask(string $serviceId, array $input = [], string $account = self::ALICE, string $identity = self::ALICE_ID): string
    {
        return self::refusal(fn (): array => $this->comeback()->ask($identity, $account, AuditFixtures::client(), $input + ['service_id' => $serviceId, 'total' => self::TOTAL]));
    }

    /** @return array{string, ?string, bool} the last day it is kept, how far its return is, whether it can be asked for */
    private function shown(): array
    {
        $closure = $this->customerView()['closure'];
        self::assertIsArray($closure);
        self::assertIsString($closure['kept_until']);
        self::assertTrue($closure['comeback'] === null || is_string($closure['comeback']));
        self::assertIsBool($closure['can_ask']);

        return [substr($closure['kept_until'], 0, 10), $closure['comeback'], $closure['can_ask']];
    }

    /** @return array<string, mixed> */
    private function customerView(): array
    {
        return $this->customer->overview(self::ALICE)[0];
    }

    private function comebackOrder(string $serviceId): string
    {
        return self::text("SELECT r.order_id FROM hosting_closures cl JOIN hosting_renewals r ON r.id = cl.comeback_renewal_id WHERE cl.service_id = '{$serviceId}'");
    }

    private function expireInvoice(): void
    {
        $due = $this->invoices->dueForExpiry($this->clock->now(), 10);
        self::assertCount(1, $due);
        self::assertTrue($this->invoices->expire($due[0]['invoice_id'], $this->clock->now()));
    }

    /** HO-82: 14 days from the end, one last warning on day 11, and more days when that was late. */
    public function testTheFilesAreKeptAndTheLastWarningComesThreeDaysBefore(): void
    {
        $id = $this->ended();
        $mail = $this->outbox->queued[0]['parameters'];
        self::assertSame(['ended_off', '2027-12-15T12:00:00Z', '1'], [$mail['stage'], $mail['kept_until'], $mail['comeback']]);
        self::assertSame(['2027-12-15', null, true], $this->shown());
        $this->days(10);
        $this->stop();
        self::assertSame(['ended_off'], $this->told());
        $this->days(1);
        $this->stop();
        $this->stop();
        self::assertSame(['ended_off', 'deleting'], $this->told());
        self::assertSame('2027-12-15T12:00:00Z', $this->outbox->queued[1]['parameters']['kept_until']);
        // Nothing here deletes anything, however long it takes.
        $this->days(40);
        $this->stop();
        self::assertSame(['terminated', 'Not renewed', '2027-12-01'], $this->now($id));
        self::assertSame(['2027-12-15', null, false], $this->shown());
        self::assertSame('period_over', $this->ask($id));
    }

    public function testALateWarningMovesTheDay(): void
    {
        $this->ended();
        $this->days(20);
        $this->stop();
        self::assertSame('2027-12-24T12:00:00Z', $this->outbox->queued[1]['parameters']['kept_until']);
        self::assertSame(['2027-12-24', null, true], $this->shown());
    }

    /** Nobody to write to: no warning is counted, so the files cannot become due. */
    public function testWithoutAnybodyToWarnItIsNotNoticed(): void
    {
        $id = $this->ended();
        self::pdo()->exec("UPDATE identities SET email = 'not an address' WHERE id = '" . self::ALICE_ID . "'");
        $this->days(12);
        $this->stop();
        self::assertSame(['ended_off'], $this->told());
        self::assertSame([['noticed_at' => null]], self::rows("SELECT noticed_at FROM hosting_closures WHERE service_id = '{$id}'"));
    }

    /** HO-85: one invoice at today's renewal price, three days to pay, and a period that starts the day it is paid. */
    public function testEndedHostingComesBackOncePaid(): void
    {
        $id = $this->ended();
        $this->days(5);
        self::assertSame(['Starter', self::TOTAL, 3], (static fn (array $q): array => [$q['plan'], $q['total'], $q['pay_days']])($this->comeback()->quote(self::ALICE_ID, self::ALICE, $id)));
        self::assertSame('allowed', $this->ask($id));
        self::assertSame(['2027-12-15', 'invoiced', false], $this->shown());
        $view = $this->customerView();
        self::assertIsArray($view['closure']);
        self::assertSame(['2027-12-09', false], [substr((string) (is_string($view['closure']['pay_until']) ? $view['closure']['pay_until'] : ''), 0, 10), $view['overdue']]);
        self::assertIsArray($view['renewal']);
        self::assertSame(self::TOTAL, $view['renewal']['total']);
        self::assertSame('period_over', $this->ask($id), 'one invoice is enough');

        $this->days(2);
        $this->pay($this->comebackOrder($id));
        $this->work();
        self::assertSame('suspended', $this->state($id));
        $this->stop();
        // Paid on 8 Dec: a year from that day, and nothing for the days it was off.
        self::assertSame(['active', null, '2028-12-08'], $this->now($id));
        self::assertSame(['ended_off', 'back'], $this->told());
        self::assertSame([null, true], [$this->customerView()['closure'], $this->customerView()['renews']]);
        self::assertSame([['close_code' => 'returned']], self::rows('SELECT close_code FROM hosting_closures'));
        self::assertSame([], $this->alerts);

        // It renews like any other, and can end again with its own 14 days.
        $this->days(355);
        $this->renew();
        self::assertNotNull($this->renewals->open($id));
        self::pdo()->exec("UPDATE hosting_services SET renew = 0 WHERE id = '{$id}'");
        $this->invoices->cancel(self::ALICE, $this->renewalOrder($id), $this->clock->now());
        $this->days(11);
        $this->stop();
        self::assertSame('terminated', $this->state($id));
        self::assertSame([null, true], array_slice($this->shown(), 1));
    }

    /** HO-85: also after an unpaid renewal ended it; the overdue invoice is not asked for again. */
    public function testUnpaidHostingComesBackToo(): void
    {
        $id = $this->late(3);
        $this->stop();
        $this->days(27);
        $this->expireInvoice();
        $this->stop();
        self::assertSame(['suspended', 'ended'], $this->told());
        self::assertSame('allowed', $this->ask($id));
        $this->pay($this->comebackOrder($id));
        $this->work();
        $this->stop();
        self::assertSame(['active', null, '2028-12-31'], $this->now($id));
        self::assertSame([['open' => 0]], self::rows('SELECT COUNT(*) AS open FROM hosting_suspensions WHERE closed_at IS NULL'));
    }

    /** HO-85: not paid in three days: the old date again, no second try, and the last warning still comes. */
    public function testAnUnpaidReturnLapses(): void
    {
        $id = $this->ended();
        $this->days(9);
        self::assertSame('allowed', $this->ask($id));
        $this->days(2);
        $this->stop();
        self::assertSame(['ended_off'], $this->told(), 'no warning while the invoice is open');
        $this->days(1);
        $this->expireInvoice();
        self::assertSame(['2027-12-15', 'lapsed', false], $this->shown());
        self::assertNull($this->customerView()['renewal']);
        self::assertSame('period_over', $this->ask($id));
        $this->stop();
        self::assertSame(['ended_off', 'deleting'], $this->told());
        self::assertSame(['2027-12-16', 'lapsed', false], $this->shown());
        self::assertSame('terminated', $this->state($id));
    }

    /** HO-85: asked in the last hour, it can still be paid after the 14 days. */
    public function testItCanBePaidAfterTheLastDay(): void
    {
        $id = $this->ended();
        $this->days(13);
        self::assertSame('allowed', $this->ask($id));
        $this->days(2);
        $this->stop();
        $this->pay($this->comebackOrder($id));
        $this->work();
        $this->stop();
        self::assertSame(['active', null, '2028-12-16'], $this->now($id));
    }

    /** H-38: whose it is, what was shown, and a stop by staff. */
    public function testWhoCannotGetItBack(): void
    {
        $id = $this->ended();
        self::assertSame(
            ['not_permitted', 'service_not_found', 'service_not_found', 'malformed_request', 'malformed_request', 'price_changed'],
            [
                $this->ask($id, identity: self::STAFF),
                $this->ask($id, account: self::BOB, identity: self::BOB_ID),
                $this->ask(str_repeat('9', 32)),
                $this->ask('nope'),
                $this->ask($id, ['pay' => 1]),
                $this->ask($id, ['total' => self::TOTAL - 1]),
            ],
        );
        self::assertSame([['made' => 0]], self::rows('SELECT COUNT(*) AS made FROM hosting_renewals'));
        self::pdo()->exec('UPDATE catalogue_prices SET renewal_minor = renewal_minor + 100');
        self::assertSame('price_changed', $this->ask($id), 'the price moved after it was shown');
    }

    /** HO-85: hosting that staff stopped stays off until that is lifted, also after it ended. */
    public function testAStopByStaffIsLiftedFirst(): void
    {
        $id = $this->hosted(self::DOMAIN);
        self::pdo()->exec("UPDATE hosting_services SET renew = 0 WHERE id = '{$id}'");
        $this->suspensions->stop($id, StopCause::Phishing, 'Report 12', self::STAFF, $this->clock->now());
        $this->days(365);
        $this->stop();
        self::assertSame('terminated', $this->state($id));
        $over = $this->outbox->queued[count($this->outbox->queued) - 1];
        self::assertSame([EmailTemplates::HOSTING_STATE, '0'], [$over['template'], $over['parameters']['comeback']]);
        self::assertSame(['period_over', false], [$this->ask($id), $this->shown()[2]]);
        $admin = $this->admin(StaffRole::ProvisioningOperator);
        self::assertSame('done', self::staffRefusal(static fn () => $admin->lift(self::STAFF, AuditFixtures::client(), ['service_id' => $id, 'note' => 'Cleaned', 'code' => '123456'])));
        self::assertSame(['terminated', 'allowed'], [$this->state($id), $this->ask($id)]);
    }

    /** HO-84: kept with a note by staff who may, one hold at a time, no warning meanwhile, and nothing is forgotten. */
    public function testStaffKeepTheFilesLonger(): void
    {
        $id = $this->ended();
        $admin = $this->admin(StaffRole::ProvisioningOperator);
        $input = ['service_id' => $id, 'note' => 'Police request 7', 'code' => '123456'];
        $keep = static fn (array $over = []): string => self::staffRefusal(static fn () => $admin->keep(self::STAFF, AuditFixtures::client(), $over + $input));
        $support = $this->admin(StaffRole::Support);
        self::assertSame('denied', self::staffRefusal(static fn () => $support->keep(self::STAFF, AuditFixtures::client(), $input)));
        self::assertSame(['invalid', 'not_found', 'done', 'changed_elsewhere'], [$keep(['note' => ' ']), $keep(['service_id' => str_repeat('9', 32)]), $keep(), $keep()]);

        $this->days(30);
        $this->stop();
        self::assertSame(['ended_off'], $this->told(), 'no last warning while it is kept');
        self::assertSame(['2027-12-15', null, true], $this->shown(), 'it can come back for as long as it is kept');
        $closure = $this->services->search('simulate', 1)[0]['closure'];
        self::assertIsArray($closure);
        self::assertIsArray($closure['hold']);
        self::assertSame('Police request 7', $closure['hold']['note']);
        self::assertStringNotContainsString('Police', json_encode($this->customerView(), JSON_THROW_ON_ERROR));

        $stop = static fn (): string => self::staffRefusal(static fn () => $admin->stopKeeping(self::STAFF, AuditFixtures::client(), ['note' => 'Settled'] + $input));
        self::assertSame(['done', 'changed_elsewhere'], [$stop(), $stop()]);
        $this->stop();
        self::assertSame(['ended_off', 'deleting'], $this->told());
        self::assertSame(['2028-01-03', null, true], $this->shown(), 'three more days after the warning');
        self::assertSame('done', $keep());
        self::assertSame([['note' => 'Police request 7', 'lift_note' => 'Settled'], ['note' => 'Police request 7', 'lift_note' => null]], self::rows('SELECT note, lift_note FROM hosting_closure_holds ORDER BY held_at'));
    }

    /** Only ended hosting can be kept. */
    public function testRunningHostingHasNoClosure(): void
    {
        $id = $this->hosted(self::DOMAIN);
        $admin = $this->admin(StaffRole::ProvisioningOperator);
        self::assertSame('not_found', self::staffRefusal(static fn () => $admin->keep(self::STAFF, AuditFixtures::client(), ['service_id' => $id, 'note' => 'x', 'code' => '123456'])));
        self::assertSame([null, 'service_not_found'], [$this->customerView()['closure'], $this->ask($id)]);
    }
}
