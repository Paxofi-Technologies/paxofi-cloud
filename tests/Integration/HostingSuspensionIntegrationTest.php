<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\AccountCredit;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Hosting\HostingChangeRefused;
use PaxofiCloud\Application\Hosting\HostingCreditRenewal;
use PaxofiCloud\Application\Hosting\HostingCreditRenewalRun;
use PaxofiCloud\Application\Hosting\HostingRenewalChoice;
use PaxofiCloud\Application\Hosting\HostingRenewalRun;
use PaxofiCloud\Application\Hosting\HostingServicesAdmin;
use PaxofiCloud\Application\Hosting\HostingStepUp;
use PaxofiCloud\Application\Hosting\HostingSuspender;
use PaxofiCloud\Application\Hosting\HostingSuspensionRun;
use PaxofiCloud\Application\Hosting\HostingWriteGuard;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingCreditRenewalStore;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\RecordingLock;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;

/** Suspending, bringing back, ending and not renewing on MySQL (migration 0084; THREAT-MODEL-HOSTING.md HO-50 to HO-56, HO-64; H-27, H-29, H-33). */
final class HostingSuspensionIntegrationTest extends HostingIntegrationTestCase
{
    private const string DOMAIN = 'simulate-verified-shop.com';

    private RecordingOutbox $outbox;
    /** @var list<string> */
    private array $alerts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = new RecordingOutbox();
    }

    private function renew(): void
    {
        (new HostingRenewalRun($this->renewals, $this->plans, $this->billing, $this->taxes, $this->orders, new RecordingLock(), $this->outbox, AuditFixtures::trail(), $this->clock, '2026-12-26', static function (): void {
        }))->runOnce();
    }

    /** A worker that has just started, so nothing it does may depend on what it remembers. */
    private function stop(): int
    {
        $switches = $this->createStub(SwitchReader::class);
        $switches->method('isOn')->willReturnCallback(fn (): bool => $this->writes);

        return (new HostingSuspensionRun(
            $this->suspensions,
            new HostingSuspender($this->servers, $this->accounts, new HostingWriteGuard(true, $switches)),
            $this->outbox,
            AuditFixtures::trail(),
            $this->clock,
            function (string $order, string $code): void {
                $this->alerts[] = $code;
            },
            function (int $wanted, int $running): void {
                $this->alerts[] = "held {$wanted} of {$running}";
            },
        ))->runOnce();
    }

    /** Hosting whose renewal was invoiced and reminded, so many days after its paid period ended. */
    private function late(int $days, string $domain = self::DOMAIN): string
    {
        $id = $this->hosted($domain);
        $this->days(355);
        $this->renew();
        $this->days(10);
        $this->renew();
        $this->days($days);

        return $id;
    }

    /** @return array{string, ?string, ?string} state, why it is suspended on the server, paid until */
    private function now(string $serviceId): array
    {
        $row = self::rows("SELECT s.state, a.suspend_reason, DATE(s.paid_until) AS until FROM hosting_services s JOIN hosting_simulated_accounts a ON a.user_name = s.user_name WHERE s.id = '{$serviceId}'")[0];
        self::assertIsString($row['state']);
        self::assertTrue($row['suspend_reason'] === null || is_string($row['suspend_reason']));
        self::assertIsString($row['until']);

        return [$row['state'], $row['suspend_reason'], $row['until']];
    }

    private function state(string $serviceId): string
    {
        return $this->now($serviceId)[0];
    }

    /** @return list<string> */
    private function told(): array
    {
        $stages = [];
        foreach ($this->outbox->queued as $mail) {
            if ($mail['template'] === EmailTemplates::HOSTING_STATE) {
                $stages[] = $mail['parameters']['stage'];
            }
        }

        return $stages;
    }

    private function renewalOrder(string $serviceId): string
    {
        $order = $this->renewals->open($serviceId)?->orderId;
        self::assertIsString($order);

        return $order;
    }

    private function startPaying(string $orderId): string
    {
        $invoice = self::rows("SELECT id, total_minor FROM invoices WHERE order_id = '{$orderId}'")[0];
        self::assertIsString($invoice['id']);
        self::assertIsInt($invoice['total_minor']);
        $id = bin2hex(random_bytes(16));
        $now = $this->clock->now();
        self::assertTrue($this->attempts->create(new NewPaymentAttempt($id, PaymentReference::generate($now), self::ALICE, $invoice['id'], self::ALICE_ID, Gateway::Paystack, Money::of($invoice['total_minor'], 'NGN'), $id, hash('sha256', $id), $now)));

        return $id;
    }

    private function choose(string $serviceId, mixed $renew, string $account = self::ALICE, string $identity = self::ALICE_ID): string
    {
        $choice = new HostingRenewalChoice($this->store, $this->renewals, $this->suspensions, $this->invoices, $this->billing, new RecordingLock(), new ScriptedRateLimiter(), AuditFixtures::trail(), $this->clock);

        return self::refusal(static fn (): array => $choice->choose($identity, $account, AuditFixtures::client(), ['service_id' => $serviceId, 'renew' => $renew]));
    }

    /** HO-50, HO-52, HO-47: stopped three days late, back once paid, with the days it was off. */
    public function testUnpaidHostingIsSuspendedAndComesBackWhenPaid(): void
    {
        $id = $this->late(2);
        $this->stop();
        self::assertSame('active', $this->state($id), 'two days after the due date');
        self::assertSame(['period_over', false], [$this->choose($id, false), $this->services->listFor(self::ALICE)[0]['renewal'] === null]);
        $this->days(1);
        $this->stop();
        $number = $this->services->listFor(self::ALICE)[0]['renewal']['invoice_number'] ?? '';
        self::assertSame(['suspended', 'Overdue invoice ' . $number, '2027-12-01'], $this->now($id));
        $seen = [$this->stop(), $this->stop()];
        self::assertSame([0, 0], $seen);
        self::assertSame(['suspended'], $this->told());
        $mail = $this->outbox->queued[count($this->outbox->queued) - 1]['parameters'];
        self::assertSame([$number, '2687500'], [$mail['invoice'], $mail['total_minor']]);
        self::assertSame('unpaid', $this->services->listFor(self::ALICE)[0]['stopped_for']);
        self::assertSame(['billing'], $this->services->search('simulate', 1)[0]['stop_reasons']);

        $this->days(10);
        $this->pay($this->renewalOrder($id));
        $this->work();
        self::assertSame('suspended', $this->state($id));
        $this->stop();
        // Ten days off: ten days more than a year.
        self::assertSame(['active', null, '2028-12-11'], $this->now($id));
        self::assertSame(['suspended', 'back'], $this->told());
        self::assertSame(0, $this->stop());
        self::assertNull($this->services->listFor(self::ALICE)[0]['stopped_for']);
        self::assertSame([], $this->alerts);
    }

    /** H-27: nobody is stopped who paid, is paying, or was not told; and nobody at night. */
    public function testWhoIsNotSuspended(): void
    {
        $id = $this->late(3);
        $order = $this->renewalOrder($id);
        $attempt = $this->startPaying($order);
        $this->stop();
        self::assertSame('active', $this->state($id), 'a payment is under way');
        self::pdo()->exec("UPDATE payment_attempts SET state = 'failed' WHERE id = '{$attempt}'");

        self::pdo()->exec('UPDATE hosting_renewal_reminders SET emailed = 0');
        $this->stop();
        self::assertSame('active', $this->state($id), 'the reminder had nobody to go to');
        self::pdo()->prepare('UPDATE hosting_renewal_reminders SET emailed = 1, sent_at = ?')->execute([$this->clock->now()->modify('-47 hours')->format('Y-m-d H:i:s')]);
        $this->stop();
        self::assertSame('active', $this->state($id), 'told less than two days ago');
        self::pdo()->prepare('UPDATE hosting_renewal_reminders SET emailed = 1, sent_at = ?')->execute([$this->clock->now()->modify('-49 hours')->format('Y-m-d H:i:s')]);

        // 17:30 in Lagos.
        $this->clock->advance('+270 minutes');
        $this->stop();
        self::assertSame('active', $this->state($id), 'after working hours');
        $this->clock->advance('+19 hours');

        // Due, but the switch is off; meanwhile the customer starts to pay.
        $this->writes = false;
        $this->stop();
        self::assertSame(['active', 'hosting_writes_off'], [$this->state($id), $this->services->search('simulate', 1)[0]['server_code']]);
        $this->writes = true;
        $attempt = $this->startPaying($order);
        $this->clock->advance('+6 minutes');
        $this->stop();
        self::assertSame(['active', null], array_slice($this->now($id), 0, 2));
        self::assertSame([['close_code' => 'withdrawn']], self::rows('SELECT close_code FROM hosting_suspensions'));
        self::pdo()->exec("UPDATE payment_attempts SET state = 'failed' WHERE id = '{$attempt}'");

        // Paid a moment before the run, and not booked yet.
        $this->pay($order);
        $this->stop();
        self::assertSame('active', $this->state($id));
        self::assertSame([[], []], [$this->told(), $this->alerts]);
    }

    /** Opened in the day, but the server only answers at night: it waits for the morning. Paying while the server is told wins. */
    public function testTheServerIsToldInWorkingHoursAndAPaymentMeanwhileIsNotLost(): void
    {
        $id = $this->late(3);
        $this->writes = false;
        $this->stop();
        $this->writes = true;
        $this->clock->advance('+10 hours');
        $this->stop();
        self::assertSame('active', $this->state($id));
        $this->clock->advance('+9 hours');
        $this->stop();
        self::assertSame('active', $this->state($id), 'eight in the morning in Lagos');
        $this->clock->advance('+2 hours');

        // The worker suspends it on the server; the payment is booked before the worker writes that down.
        $sync = $this->suspensions->nextSync($this->clock->now());
        self::assertSame($id, $sync?->service->id);
        $server = $this->servers->find(self::SERVER);
        self::assertNotNull($server);
        $this->accounts->suspend($server, $sync->service->userName, (string) $sync->serverReason);
        $this->pay($this->renewalOrder($id));
        $this->work();
        self::assertFalse($this->suspensions->settled($id, true, $this->clock->now(), static fn () => self::fail('emailed')));
        self::assertSame('suspended', $this->state($id));
        $this->stop();
        self::assertSame(['active', null, '2028-12-01'], $this->now($id));
    }

    /** HO-51, H-27: 11 of 20 at once stops nobody until staff release exactly that list. */
    public function testTooManyAtOnceWaitForStaff(): void
    {
        $this->late(0);
        $ids = [];
        for ($i = 0; $i < 20; $i++) {
            $ids[] = $this->hostedCopy($i, $i < 11);
        }
        // The first one is late as well; make it the twenty-first that is fine.
        $this->pay($this->renewalOrder(self::text("SELECT id FROM hosting_services WHERE domain = '" . self::DOMAIN . "'")));
        $this->work();
        $this->days(3);
        $this->stop();
        self::assertSame(['held 11 of 21'], $this->alerts);
        $this->clock->advance('+20 minutes');
        $this->stop();
        self::assertSame(['held 11 of 21'], $this->alerts, 'one list a day');
        self::assertEquals([['n' => 0]], self::rows("SELECT COUNT(*) AS n FROM hosting_services WHERE state = 'suspended'"));

        $admin = $this->admin();
        $hold = $admin->overview(self::STAFF, AuditFixtures::client(), '')['hold'];
        self::assertIsArray($hold);
        self::assertIsArray($hold['services']);
        self::assertSame(['2027-12-04', 11, 21, 11], [$hold['day'], $hold['wanted'], $hold['running'], count($hold['services'])]);
        $tries = [
            self::staffRefusal(fn () => $admin->release(self::STAFF, AuditFixtures::client(), ['day' => $hold['day'], 'code' => '000000'])),
            self::staffRefusal(fn () => $admin->release(self::STAFF, AuditFixtures::client(), ['day' => '2027-12-01', 'code' => '123456'])),
            self::staffRefusal(fn () => $admin->release(str_repeat('8', 32), AuditFixtures::client(), ['day' => $hold['day'], 'code' => '123456'])),
            self::staffRefusal(fn () => $admin->release(self::STAFF, AuditFixtures::client(), ['day' => $hold['day'], 'code' => '123456'])),
            self::staffRefusal(fn () => $admin->release(self::STAFF, AuditFixtures::client(), ['day' => $hold['day'], 'code' => '123456'])),
        ];
        self::assertSame([HostingChangeRefused::STEP_UP, HostingChangeRefused::CHANGED_ELSEWHERE, 'denied', 'done', HostingChangeRefused::CHANGED_ELSEWHERE], $tries);
        self::assertNull($admin->overview(self::STAFF, AuditFixtures::client(), '')['hold']);
        $this->stop();
        $this->stop();
        $this->stop();
        self::assertEquals([['n' => 11]], self::rows("SELECT COUNT(*) AS n FROM hosting_services WHERE state = 'suspended'"));
        self::assertSame(array_slice($ids, 0, 11), array_values(array_filter($ids, fn (string $id): bool => $this->state($id) === 'suspended')));
    }

    /** H-29: paying does not bring back a site that staff stopped as well, and gives no days back. */
    public function testPayingDoesNotLiftAStopByStaff(): void
    {
        $id = $this->late(3);
        $this->stop();
        self::assertSame('done', $this->asStaff('stop', ['service_id' => $id, 'cause' => 'spam', 'note' => 'Report 12']));
        $this->stop();
        $this->stop();
        self::assertSame(['suspended', 'stopped'], $this->told(), 'told again, because the reason is another one');
        $this->days(5);
        $this->pay($this->renewalOrder($id));
        $this->work();
        $this->stop();
        self::assertSame(['suspended', '2028-12-01'], [$this->state($id), $this->now($id)[2]]);
        $shown = $this->services->listFor(self::ALICE)[0];
        self::assertSame(['other', 'spam'], [$shown['stopped_for'], $shown['stop_cause']]);
        self::assertSame('done', $this->asStaff('lift', ['service_id' => $id, 'note' => 'Cleaned up']));
        $this->stop();
        self::assertSame(['active', null], array_slice($this->now($id), 0, 2));
        self::assertSame(['suspended', 'stopped', 'back'], $this->told());
        self::assertSame([], $this->alerts);
    }

    /** HO-54, H-31: only with the permission, a code, a fixed reason and a note; at once, also at night; one stop at a time. */
    public function testStaffStopAnAccountAndLiftIt(): void
    {
        $id = $this->hosted(self::DOMAIN);
        $this->clock->advance('+12 hours');
        $stop = ['service_id' => $id, 'cause' => 'phishing', 'note' => 'Fake bank page, report 7'];
        $refused = [
            $this->asStaff('stop', $stop, StaffRole::Billing),
            $this->asStaff('stop', $stop, StaffRole::Support),
            $this->asStaff('stop', $stop, code: '000000'),
            $this->asStaff('stop', ['cause' => 'because'] + $stop),
            $this->asStaff('stop', ['note' => ' '] + $stop),
            $this->asStaff('stop', $stop + ['days' => 3]),
            $this->asStaff('stop', ['service_id' => str_repeat('0', 32)] + $stop),
            $this->asStaff('lift', ['service_id' => $id, 'note' => 'Nothing to lift']),
        ];
        self::assertSame(['denied', 'denied', 'step_up_failed', 'invalid', 'invalid', 'invalid', 'not_found', 'changed_elsewhere'], $refused);
        self::assertSame([['n' => 0]], self::rows('SELECT COUNT(*) AS n FROM hosting_suspensions'));

        // Another service waits to be brought back; the stop goes first.
        // A fresh reading of the server, which a new account needs.
        $this->days(0);
        $other = $this->hostedCopy(1, false);
        self::pdo()->prepare('UPDATE hosting_services SET sync_at = ? WHERE id = ?')->execute([$this->clock->now()->modify('-1 hour')->format('Y-m-d H:i:s'), $other]);
        self::assertSame(['done', 'changed_elsewhere'], [$this->asStaff('stop', $stop), $this->asStaff('stop', $stop)]);
        self::assertSame($id, $this->suspensions->nextSync($this->clock->now())?->service->id);
        $this->stop();
        self::assertSame(['suspended', 'Stopped by PaxofiCloud'], array_slice($this->now($id), 0, 2));
        self::assertSame(['stopped'], $this->told());
        $mail = $this->outbox->queued[count($this->outbox->queued) - 1]['parameters'];
        self::assertSame('phishing', $mail['cause'] ?? null);
        self::assertStringNotContainsString('report 7', implode(' ', $mail), 'the note is for staff');
        $row = $this->services->search(self::DOMAIN, 1)[0];
        self::assertSame(['abuse'], $row['stop_reasons']);
        self::assertSame(['phishing', 'Fake bank page, report 7'], [$row['stop']['cause'] ?? null, $row['stop']['note'] ?? null]);

        self::assertSame(['denied', 'done'], [$this->asStaff('lift', ['service_id' => $id, 'note' => 'Fixed'], StaffRole::Billing), $this->asStaff('lift', ['service_id' => $id, 'note' => 'Fixed'])]);
        $this->stop();
        self::assertSame('active', $this->state($id));
        self::assertSame([['close_code' => 'lifted', 'close_note' => 'Fixed', 'reason' => 'abuse']], self::rows('SELECT close_code, close_note, reason FROM hosting_suspensions'));
        self::assertSame(['stopped', 'back'], $this->told());
    }

    /** HO-R11: a service nobody could suspend is over as soon as staff stop it. */
    public function testAServiceLeftRunningEndsWhenStaffStopIt(): void
    {
        $id = $this->late(31);
        $closing = $this->invoices->dueForExpiry($this->clock->now(), 10);
        self::assertTrue($this->invoices->expire($closing[0]['invoice_id'], $this->clock->now()));
        $this->stop();
        self::assertSame('active', $this->state($id));
        self::assertSame('done', $this->asStaff('stop', ['service_id' => $id, 'cause' => 'other', 'note' => 'Never paid']));
        $this->stop();
        self::assertSame('terminated', $this->state($id));
        self::assertSame(['stopped', 'ended'], $this->told());
    }

    /** HO-54, HO-72, H-31: more time once per period; it moves the suspension and the end, never the invoice. */
    public function testExtraDaysForALateCustomer(): void
    {
        $id = $this->late(3);
        $this->stop();
        $this->days(1);
        $order = $this->renewalOrder($id);
        $invoice = self::rows("SELECT total_minor, due_at, expires_at, status FROM invoices WHERE order_id = '{$order}'");
        $give = ['service_id' => $id, 'days' => 7, 'note' => 'Salary comes on the 8th'];
        $results = [
            $this->asStaff('giveDays', $give, StaffRole::Abuse),
            $this->asStaff('giveDays', ['days' => 15] + $give, StaffRole::Billing),
            $this->asStaff('giveDays', ['days' => '7'] + $give, StaffRole::Billing),
            $this->asStaff('giveDays', $give, StaffRole::Billing),
            $this->asStaff('giveDays', $give, StaffRole::Billing),
        ];
        self::assertSame(['denied', 'invalid', 'invalid', 'done', 'changed_elsewhere'], $results);
        self::assertSame($invoice, self::rows("SELECT total_minor, due_at, expires_at, status FROM invoices WHERE order_id = '{$order}'"));
        $this->stop();
        self::assertSame('active', $this->state($id));
        self::assertSame(['suspended', 'more_time', 'back'], $this->told());

        // Day 9: running. Day 10: suspended again.
        $this->days(5);
        $this->renew();
        $this->stop();
        self::assertSame('active', $this->state($id));
        $this->days(1);
        $this->stop();
        self::assertSame('suspended', $this->state($id));
        $end = $this->clock->now()->modify('+27 days')->format('Y-m-d');
        $open = $this->attempts->payableInvoice(self::ALICE, $order)?->expiresAt;
        self::assertSame([$end, $end, $end], [$open?->format('Y-m-d'), substr($this->orders->find(self::ALICE, $order)['expires_at'] ?? '', 0, 10), substr($this->orders->invoiceForOrder(self::ALICE, $order)['expires_at'] ?? '', 0, 10)]);

        // Paid on day 12: one day off before the extra time and two after it are given back.
        $this->days(2);
        $this->pay($order);
        $this->work();
        $this->stop();
        self::assertSame(['active', null, '2028-12-04'], $this->now($id));
        self::assertSame('nothing_due', $this->asStaff('giveDays', $give, StaffRole::Billing));
    }

    /** HO-72: with 14 more days the service ends on day 44, not 30. */
    public function testExtraDaysMoveTheEnd(): void
    {
        $id = $this->late(20);
        $this->stop();
        self::assertSame('done', $this->asStaff('giveDays', ['service_id' => $id, 'days' => 14, 'note' => 'In hospital'], StaffRole::Billing));
        $mail = $this->outbox->queued[count($this->outbox->queued) - 1]['parameters'];
        self::assertSame(['more_time', '0'], [$mail['stage'], $mail['runs'] ?? null], 'day 17 has passed, so it stays suspended');
        $this->days(11);
        $this->renew();
        $this->stop();
        self::assertSame([[], 'suspended'], [$this->invoices->dueForExpiry($this->clock->now(), 10), $this->state($id)]);
        $this->days(13);
        $closing = $this->invoices->dueForExpiry($this->clock->now(), 10);
        self::assertTrue($this->invoices->expire($closing[0]['invoice_id'], $this->clock->now()));
        $this->stop();
        self::assertSame('terminated', $this->state($id));
    }

    /** HO-46, HO-74: the whole invoice or nothing, once a day from a week before, while the member who chose it may pay. */
    public function testRenewalFromAccountCredit(): void
    {
        $id = $this->hosted(self::DOMAIN);
        $choose = ['service_id' => $id, 'enabled' => true, 'accept_terms' => true];
        $results = [
            $this->credit(['service_id' => $id, 'enabled' => true]),
            $this->credit(['enabled' => 'yes'] + $choose),
            $this->credit($choose, self::BOB),
            $this->credit($choose, identity: self::STAFF),
            $this->credit($choose),
            $this->credit($choose),
        ];
        self::assertSame(['terms_not_accepted', 'malformed_request', 'not_permitted', 'not_permitted', 'allowed', 'allowed'], $results);
        self::assertSame([['enabled' => 1, 'terms_version' => '2026-12-26', 'actor_id' => self::ALICE_ID]], self::rows('SELECT enabled, terms_version, actor_id FROM hosting_credit_renewals'));

        $this->days(355);
        $this->renew();
        self::assertSame('1', $this->outbox->queued[count($this->outbox->queued) - 1]['parameters']['from_credit'] ?? null);
        self::assertSame(0, $this->fromCredit(), 'ten days before');
        $this->days(3);
        self::assertSame([1, 0], [$this->fromCredit(), $this->fromCredit()], 'once a day');
        $this->days(1);
        self::assertSame(1, $this->fromCredit());
        self::assertSame(['insufficient_credit'], $this->creditMails(), 'told once');

        // One kobo short, then enough.
        $order = $this->renewalOrder($id);
        $this->overpay(2_687_499);
        $this->days(1);
        $this->fromCredit();
        self::assertSame('insufficient_credit', $this->creditView($id)['last_outcome']);
        $this->overpay(1);
        // The member who turned it on has left the account.
        $left = str_repeat('7', 32);
        self::pdo()->exec("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            SELECT '{$left}', 'ben@example.test', SHA2('ben@example.test', 256), 'Ben', phone_e164, password_hash, 'active', 'v1', NOW(6), NOW(6) FROM identities LIMIT 1");
        self::pdo()->exec("UPDATE hosting_credit_renewals SET actor_id = '{$left}'");
        $this->days(1);
        $this->fromCredit();
        self::assertSame(['insufficient_credit', 'consent_lapsed'], $this->creditMails());
        self::pdo()->exec("UPDATE hosting_credit_renewals SET actor_id = '" . self::ALICE_ID . "'");

        // Stopped by staff: no money is taken for it.
        self::assertSame('done', $this->asStaff('stop', ['service_id' => $id, 'cause' => 'malware', 'note' => 'Scanner']));
        $this->days(1);
        self::assertSame(0, $this->fromCredit());
        self::assertSame('done', $this->asStaff('lift', ['service_id' => $id, 'note' => 'Clean']));

        self::assertSame(1, $this->fromCredit());
        self::assertSame([['status' => 'paid']], self::rows("SELECT status FROM invoices WHERE order_id = '{$order}'"));
        self::assertSame(0, $this->accountCredit()->available(self::ALICE, Currency::NGN));
        $this->jobs->start($order, $this->clock->now());
        $this->work();
        self::assertSame('2028-12-01', $this->now($id)[2]);
        self::assertSame(['insufficient_credit', 'consent_lapsed', 'renewed'], $this->creditMails());
        $this->days(1);
        self::assertSame(0, $this->fromCredit());

        self::assertSame('allowed', $this->credit(['service_id' => $id, 'enabled' => false]));
        self::assertFalse($this->creditView($id)['enabled']);
        self::assertSame('allowed', $this->choose($id, false));
        self::assertSame('renewal_off', $this->credit($choose));
    }

    private function accountCredit(): AccountCredit
    {
        return Resolve::get(AppFactory::create(self::basePath())->container(), AccountCredit::class);
    }

    private function credits(): MysqlHostingCreditRenewalStore
    {
        $container = AppFactory::create(self::basePath())->container();

        return new MysqlHostingCreditRenewalStore(Resolve::get($container, Connection::class), Resolve::get($container, Repository::class), Resolve::get($container, TransactionManager::class));
    }

    private function creditChoice(): HostingCreditRenewal
    {
        return new HostingCreditRenewal($this->credits(), $this->billing, $this->accountCredit(), new ScriptedRateLimiter(), AuditFixtures::trail(), $this->clock, '2026-12-26');
    }

    /** @param array<string, mixed> $input */
    private function credit(array $input, string $account = self::ALICE, string $identity = self::ALICE_ID): string
    {
        $choice = $this->creditChoice();

        return self::refusal(static fn (): array => $choice->change($identity, $account, AuditFixtures::client(), $input));
    }

    /** @return array{service_id: string, enabled: bool, last_outcome: ?string} */
    private function creditView(string $serviceId): array
    {
        $view = $this->creditChoice()->view(self::ALICE);
        self::assertSame([$serviceId], array_column($view['services'], 'service_id'));

        return $view['services'][0];
    }

    private function fromCredit(): int
    {
        return (new HostingCreditRenewalRun($this->credits(), $this->accountCredit(), $this->billing, $this->outbox, AuditFixtures::trail(), $this->clock))->runOnce();
    }

    /** A second payment of an invoice that is paid already becomes account credit (PY-12). */
    private function overpay(int $minor): void
    {
        $invoice = self::text("SELECT id FROM invoices WHERE status = 'paid' ORDER BY issued_at LIMIT 1");
        [$id, $reference, $now] = [bin2hex(random_bytes(16)), PaymentReference::generate($this->clock->now()), $this->clock->now()];
        self::pdo()->prepare("INSERT INTO payment_attempts (id, reference, account_id, invoice_id, initiated_by, gateway, state, amount_minor, currency, idempotency_key, request_hash, created_at, state_changed_at)
            VALUES (?, ?, ?, ?, ?, 'paystack', 'pending', ?, 'NGN', ?, ?, NOW(6), NOW(6))")
            ->execute([$id, $reference->value, self::ALICE, $invoice, self::ALICE_ID, $minor, $id, hash('sha256', $id)]);
        $this->attempts->recordSuccess($id, new GatewayVerification($reference, PaymentOutcome::Succeeded, Money::of($minor, 'NGN'), (string) random_int(1, 1_000_000_000), $now, null), $now);
    }

    /** @return list<string> */
    private function creditMails(): array
    {
        $outcomes = [];
        foreach ($this->outbox->queued as $mail) {
            if ($mail['template'] === EmailTemplates::HOSTING_CREDIT_RENEWAL) {
                $outcomes[] = $mail['parameters']['outcome'];
            }
        }

        return $outcomes;
    }

    /**
     * @param 'stop'|'lift'|'giveDays' $action
     * @param array<string, mixed> $input
     */
    private function asStaff(string $action, array $input, StaffRole $role = StaffRole::Abuse, string $code = '123456'): string
    {
        $admin = $this->admin($role);
        $input['code'] = $code;

        return self::staffRefusal(static function () use ($admin, $action, $input): void {
            match ($action) {
                'stop' => $admin->stop(self::STAFF, AuditFixtures::client(), $input),
                'lift' => $admin->lift(self::STAFF, AuditFixtures::client(), $input),
                'giveDays' => $admin->giveDays(self::STAFF, AuditFixtures::client(), $input),
            };
        });
    }

    /** HO-55, H-33: over after 30 days; the account stays on the server and the domain stays taken. */
    public function testUnpaidHostingEndsAfterThirtyDaysAndNothingIsDeleted(): void
    {
        $id = $this->late(3);
        $this->stop();
        $this->days(27);
        $this->renew();
        $this->stop();
        self::assertSame('suspended', $this->state($id), 'the invoice can still be paid');
        $closing = $this->invoices->dueForExpiry($this->clock->now(), 10);
        self::assertTrue($this->invoices->expire($closing[0]['invoice_id'], $this->clock->now()));
        $this->stop();
        self::assertSame('terminated', $this->state($id));
        self::assertStringStartsWith('Overdue invoice ', (string) $this->now($id)[1]);
        self::assertSame(['suspended', 'ended'], $this->told());
        $this->renew();
        self::assertNull($this->renewals->open($id));
        self::assertTrue($this->domains->hosted(self::DOMAIN, self::BOB));
        self::assertSame([self::SERVER => 1], $this->services->liveCounts());
        self::assertSame('service_not_found', $this->choose($id, true));
    }

    /** HO-56: off and on until the period ends; off means no invoice, one notice, and the end that day. */
    public function testNotRenewing(): void
    {
        $id = $this->hosted(self::DOMAIN);
        $this->days(355);
        $this->renew();
        $order = $this->renewalOrder($id);
        $refused = [$this->choose($id, 'no'), $this->choose($id, false, self::BOB), $this->choose($id, false, identity: self::STAFF)];
        $attempt = $this->startPaying($order);
        $refused[] = $this->choose($id, false);
        self::assertSame(['malformed_request', 'not_permitted', 'not_permitted', 'renewal_payment_pending'], $refused);
        self::pdo()->exec("UPDATE payment_attempts SET state = 'failed' WHERE id = '{$attempt}'");

        self::assertSame('allowed', $this->choose($id, false));
        self::assertSame([['status' => 'cancelled']], self::rows("SELECT status FROM orders WHERE id = '{$order}'"));
        $this->renew();
        self::assertSame([null, false], [$this->renewals->open($id), $this->services->listFor(self::ALICE)[0]['renews']]);
        $this->stop();
        self::assertSame([], $this->told(), 'ten days before');
        $this->days(4);
        $this->stop();
        $this->stop();
        self::assertSame(['ending'], $this->told());
        self::assertSame('allowed', $this->choose($id, true));
        $this->renew();
        self::assertNotSame($order, $this->renewalOrder($id));
        self::assertSame('allowed', $this->choose($id, false));

        $this->days(6);
        $this->stop();
        self::assertSame(['terminated', 'Not renewed', '2027-12-01'], $this->now($id));
        self::assertSame(['ending', 'ended_off'], $this->told());
        self::assertSame('service_not_found', $this->choose($id, true));
    }

    /** HO-64: a server that does not answer is asked again with longer waits, and staff hear about it. */
    public function testAServerThatDoesNotAnswerIsAskedAgain(): void
    {
        $id = $this->late(3, 'simulate-verified-down.com');
        self::pdo()->exec("UPDATE hosting_servers SET host_name = 'simulate-down.hosting.test'");
        $tries = 0;
        for ($minute = 0; $minute < 45; $minute++) {
            $tries += $this->stop();
            $this->clock->advance('+1 minute');
        }
        self::assertSame(['active', 6], [$this->state($id), $tries]);
        self::assertSame(['server_unreachable', 'server_unreachable'], $this->alerts);
        self::pdo()->exec("UPDATE hosting_servers SET host_name = 'web1.hosting.test'");
        $this->clock->advance('+15 minutes');
        $this->stop();
        self::assertSame('suspended', $this->state($id));
    }

    /** A copy of the first service with its own domain and, when late, its own unpaid renewal. */
    private function hostedCopy(int $i, bool $late): string
    {
        $this->clock->advance('+1 second');
        $order = $this->paid("simulate-verified-{$i}.com");
        $this->work();
        $id = self::text("SELECT id FROM hosting_services WHERE order_id = '{$order}'");
        if ($late) {
            self::pdo()->exec("UPDATE hosting_services SET paid_until = '2027-12-01 12:00:00', term_started_at = '2026-12-01 12:00:00' WHERE id = '{$id}'");
            $this->renew();
        }

        return $id;
    }

    private function admin(StaffRole $role = StaffRole::Billing): HostingServicesAdmin
    {
        $staff = new InMemoryStaffDirectory();
        $staff->add(self::STAFF, 'active', $role);
        $staff->add(str_repeat('8', 32), 'active', StaffRole::Support);
        $stepUp = new HostingStepUp(new ScriptedRateLimiter(), static fn (string $staffId, string $code): bool => $code === '123456', AuditFixtures::trail());

        return new HostingServicesAdmin(new StaffAuthorizer($staff, AuditFixtures::trail()), $this->services, $this->suspensions, $stepUp, $this->clock, AuditFixtures::trail(), $this->outbox);
    }

    /** @param \Closure(): void $call */
    private static function staffRefusal(\Closure $call): string
    {
        try {
            $call();
        } catch (HostingChangeRefused $e) {
            return $e->reason;
        } catch (StaffPermissionDenied) {
            return 'denied';
        }

        return 'done';
    }

    private static function text(string $sql): string
    {
        $value = array_values(self::rows($sql)[0])[0];
        self::assertIsString($value);

        return $value;
    }
}
