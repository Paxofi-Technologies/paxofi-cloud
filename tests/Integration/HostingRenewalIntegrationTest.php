<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Hosting\HostingRenewal;
use PaxofiCloud\Application\Hosting\HostingRenewalRun;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Payments\OrderCancellation;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\RecordingLock;
use PaxofiCloud\Tests\Support\RecordingOutbox;

/** Renewing hosting on MySQL (migration 0083; THREAT-MODEL-HOSTING.md HO-44, HO-45, HO-47 to HO-49, HO-57; H-28, H-30). */
final class HostingRenewalIntegrationTest extends HostingIntegrationTestCase
{
    private const int WITH_VAT = 2_687_500;

    private RecordingOutbox $outbox;
    /** @var list<array{string, string}> */
    private array $alerts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = new RecordingOutbox();
    }

    /** A worker that has just started, so nothing it does may depend on what it remembers. */
    private function renew(?RecordingLock $lock = null): int
    {
        return $this->worker($lock)->runOnce();
    }

    private function worker(?RecordingLock $lock = null): HostingRenewalRun
    {
        return new HostingRenewalRun($this->renewals, $this->plans, $this->billing, $this->taxes, $this->orders, $lock ?? new RecordingLock(), $this->outbox, AuditFixtures::trail(), $this->clock, '2026-12-26', function (string $order, string $code): void {
            $this->alerts[] = [$order, $code];
        });
    }

    /** @return list<string> the stages emailed so far */
    private function stages(): array
    {
        $stages = [];
        foreach ($this->outbox->queued as $mail) {
            self::assertSame(EmailTemplates::HOSTING_RENEWAL, $mail['template']);
            $stages[] = $mail['parameters']['stage'];
        }

        return $stages;
    }

    private function renewalOrder(string $serviceId): string
    {
        $order = $this->renewals->open($serviceId)?->orderId;
        self::assertIsString($order);

        return $order;
    }

    /** @return array{string, string} paid until, state */
    private function dates(): array
    {
        $service = $this->services->listFor(self::ALICE)[0];

        return [(string) $service['paid_until']?->format('Y-m-d'), $service['state']];
    }

    /** H-28: one invoice, one email per stage and one term, however often anything runs. */
    public function testARenewalIsInvoicedOnceRemindedAndPaidEarly(): void
    {
        $id = $this->hosted('simulate-verified-shop.com');
        $this->days(350);
        self::assertSame(0, $this->renew(), 'fifteen days before');
        $this->days(1);
        self::assertSame(2, $this->renew());
        $counts = [$this->renew(), $this->renew()];
        self::assertSame([0, 0], $counts);
        self::assertEquals([['kind' => 'hosting_renew', 'price_minor' => 2_500_000, 'total_minor' => self::WITH_VAT, 'placed_by' => self::ALICE_ID]], self::rows(
            "SELECT l.kind, l.price_minor, l.total_minor, o.placed_by FROM order_lines l JOIN orders o ON o.id = l.order_id WHERE l.kind = 'hosting_renew'",
        ));
        self::assertSame([['due' => '2027-12-01', 'closes' => '2027-12-31', 'description' => 'Web hosting renewal: Starter for simulate-verified-shop.com (1 year)']], self::rows(
            "SELECT DATE(i.due_at) AS due, DATE(i.expires_at) AS closes, n.description FROM invoices i JOIN invoice_lines n ON n.invoice_id = i.id WHERE n.description LIKE '%renewal%'",
        ));
        $mail = $this->outbox->queued[0]['parameters'];
        self::assertSame(['invoice', '2000000', '2500000', (string) self::WITH_VAT], [$mail['stage'], $mail['last_price_minor'], $mail['price_minor'], $mail['total_minor']]);
        $shown = $this->services->listFor(self::ALICE)[0]['renewal'];
        self::assertSame([self::WITH_VAT, 2_500_000, 2_000_000, false], [$shown['total'] ?? null, $shown['price'] ?? null, $shown['last_price'] ?? null, $shown['paying'] ?? null]);
        self::assertSame($mail['invoice'], $this->services->search('simulate', 10)[0]['renewal_invoice']);

        $order = $this->renewalOrder($id);
        self::assertSame('order_not_cancellable', $this->cancelAsCustomer($order));
        $this->days(7);
        $this->renew();
        $this->renew();
        self::assertSame(['invoice', 'd7'], $this->stages());

        $this->pay($order);
        $this->work();
        self::assertSame('succeeded', $this->job($order)[0]);
        self::assertSame(['2028-12-01', 'active'], $this->dates());
        self::assertNull($this->services->listFor(self::ALICE)[0]['renewal']);
        $paid = $this->renewals->forLine($order, 1);
        self::assertNotNull($paid);
        self::assertFalse($this->renewals->book($paid, $this->clock->now()), 'the same renewal gives one term');
        // HO-48: until the next term starts, the plan stays.
        self::assertSame('renewal_paid', $this->changes->options(self::ALICE, $id)['problem']);
        $this->days(5);
        self::assertSame(0, $this->renew());
        self::assertSame(['invoice', 'd7'], $this->stages());

        // HO-57: refunded in full before it starts, the term goes back, and is not invoiced again.
        $invoice = self::rows("SELECT i.id FROM invoices i JOIN order_lines l ON l.order_id = i.order_id WHERE l.kind = 'hosting_renew'")[0]['id'];
        self::assertIsString($invoice);
        $this->refunds->creditPlanChange(str_repeat('b', 32), $invoice, self::WITH_VAT - 1, $this->clock->now());
        $this->renew();
        self::assertSame('2028-12-01', $this->dates()[0], 'a part refund changes no dates');
        $this->refunds->creditPlanChange(str_repeat('c', 32), $invoice, 1, $this->clock->now());
        $this->renew();
        self::assertSame('2027-12-01', $this->dates()[0]);
        $counts = [$this->renew(), count($this->stages())];
        self::assertSame([0, 2], $counts);
        self::assertSame('before_start', $this->services->search('simulate', 10)[0]['renewal_refunded']);
        self::assertEquals(['price' => 2_000_000, 'started' => '2026-12-01'], self::rows('SELECT term_price_minor AS price, DATE(term_started_at) AS started FROM hosting_services')[0]);
    }

    /** H-30: paid six days late, the next term still starts where the last one ended. After an outage only the latest reminder is sent. */
    public function testPayingLateGainsNoDays(): void
    {
        $id = $this->hosted('simulate-verified-shop.com');
        $this->days(371);
        $this->renew();
        self::assertSame(['late'], $this->stages());
        $order = $this->renewalOrder($id);
        // HO-49: nothing while a payment is under way.
        $invoice = self::rows("SELECT i.id FROM invoices i JOIN order_lines l ON l.order_id = i.order_id WHERE l.kind = 'hosting_renew'")[0]['id'];
        self::assertIsString($invoice);
        $attempt = new NewPaymentAttempt(str_repeat('d', 32), PaymentReference::generate($this->clock->now()), self::ALICE, $invoice, self::ALICE_ID, Gateway::Paystack, Money::of(self::WITH_VAT, 'NGN'), 'open', hash('sha256', 'open'), $this->clock->now());
        self::assertTrue($this->attempts->create($attempt));
        $this->days(18);
        $this->renew();
        self::assertSame(['late'], $this->stages());
        self::assertTrue($this->services->listFor(self::ALICE)[0]['renewal']['paying'] ?? false);
        self::assertSame('payment_in_progress', $this->invoices->cancel(self::ALICE, $order, $this->clock->now()), 'so a plan change is refused too');
        self::pdo()->exec("UPDATE payment_attempts SET state = 'failed' WHERE id = '" . str_repeat('d', 32) . "'");
        $this->renew();
        self::assertSame(['late', 'last'], $this->stages());
        $this->pay($order);
        $this->work();
        self::assertSame('2028-12-01', $this->dates()[0]);

        // HO-57: refunded after it started, dates stay and staff see it.
        $this->refunds->creditPlanChange(str_repeat('c', 32), $invoice, self::WITH_VAT, $this->clock->now());
        $this->renew();
        self::assertEquals([['until' => '2028-12-01']], self::rows('SELECT DATE(paid_until) AS until FROM hosting_services'));
        self::assertSame('after_start', $this->services->search('simulate', 10)[0]['renewal_refunded']);
    }

    /** Not paid by day +30: the invoice closes and no other is made. */
    public function testAnUnpaidRenewalCloses(): void
    {
        $id = $this->hosted('simulate-verified-shop.com');
        $this->days(352);
        $this->renew();
        $order = $this->renewalOrder($id);
        // Staff cancelled it, so the next run makes a new one.
        self::assertSame('cancelled', $this->invoices->cancel(self::ALICE, $order, $this->clock->now()));
        $this->renew();
        self::assertNotSame($order, $this->renewalOrder($id));
        $this->days(43);
        $closing = $this->invoices->dueForExpiry($this->clock->now(), 10);
        self::assertCount(1, $closing);
        self::assertTrue($this->invoices->expire($closing[0]['invoice_id'], $this->clock->now()));
        $counts = [$this->renew(), count(self::rows('SELECT id FROM hosting_renewals'))];
        self::assertSame([0, 2], $counts);
        self::assertNull($this->renewals->open($id));
    }

    /** H-30, HO-48: a change near a renewal replaces the invoice, and a renewed term is compared at renewal prices on both sides. */
    public function testChangingPlanAroundARenewal(): void
    {
        $id = $this->hosted('simulate-verified-shop.com');
        $this->days(352);
        $this->renew();
        $first = $this->renewalOrder($id);
        [$change] = $this->move($id, 'business');
        self::assertIsString($change);
        self::assertSame([['status' => 'cancelled']], $this->orderStatus($first));
        self::assertSame(0, $this->renew(), 'not while the change waits for payment');
        $this->pay($change);
        $this->work();
        $this->renew();
        $renewal = $this->renewalOrder($id);
        self::assertSame(['invoice', 'invoice'], $this->stages());
        self::assertSame('5500000', $this->outbox->queued[1]['parameters']['price_minor']);
        $this->pay($renewal);
        $this->work();

        $this->days(14);
        // Half a day into the new term. Its price is 5,500,000; Starter renews at 2,500,000.
        [, $pay, $credit] = $this->move($id, 'starter');
        // 3,000,000 x 365 / 366 (2028 is a leap year), with its VAT.
        self::assertSame([0, 3_216_188], [$pay, $credit]);
        $this->changePlans();
        self::assertSame('Starter', $this->services->listFor(self::ALICE)[0]['plan']);
        $from = self::rows('SELECT DISTINCT i.order_id FROM hosting_plan_change_credits k JOIN invoices i ON i.id = k.invoice_id');
        self::assertSame([['order_id' => $renewal]], $from);
        // Back up costs the same: no credit for a larger plan.
        self::assertSame($credit, $this->move($id, 'business')[1]);
    }

    /** HO-45: no price, no invoice, and staff hear about it once a day; a plan off sale still renews; HO-48: the lock of a plan change is kept. */
    public function testWhatStopsAnInvoice(): void
    {
        $id = $this->hosted('simulate-verified-shop.com');
        $this->days(352);
        self::pdo()->exec("UPDATE catalogue_plans SET state = 'retired' WHERE slug = 'starter'");
        $busy = new RecordingLock();
        $busy->busy = true;
        $this->renew($busy);
        self::assertNull($this->renewals->open($id));

        self::pdo()->exec('DELETE FROM account_members');
        $worker = $this->worker();
        $worker->runOnce();
        $this->clock->advance('+20 minutes');
        $worker->runOnce();
        self::assertSame(['no_account_owner'], array_column($this->alerts, 1));
        self::pdo()->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([self::ALICE, self::ALICE_ID]);

        // A run that stopped after it had placed the order: the next one finds the same order.
        $this->renew();
        $order = $this->renewalOrder($id);
        self::pdo()->exec("UPDATE hosting_renewals SET state = 'making', order_id = NULL, line_no = NULL, price_minor = NULL");
        self::assertSame(HostingRenewal::MAKING, $this->renewals->open($id)?->state);
        $this->renew();
        self::assertSame($order, $this->renewalOrder($id));

        // Never in the first hour of the day in Lagos.
        $this->invoices->cancel(self::ALICE, $order, $this->clock->now());
        $this->clock->advance(sprintf('+%d minutes', (24 + 23 - (int) $this->clock->now()->format('G')) * 60 % 1440 + 10));
        self::assertSame('23', $this->clock->now()->format('G'));
        self::assertSame(0, $this->renew());
        self::assertNull($this->renewals->open($id));
    }

    /** @return list<array<string, mixed>> */
    private function orderStatus(string $orderId): array
    {
        $query = self::pdo()->prepare('SELECT status FROM orders WHERE id = ?');
        $query->execute([$orderId]);
        /** @var list<array<string, mixed>> */
        return $query->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function cancelAsCustomer(string $orderId): string
    {
        try {
            (new OrderCancellation($this->invoices, $this->billing, $this->createStub(RateLimiter::class), AuditFixtures::trail(), $this->clock))->cancel(self::ALICE_ID, self::ALICE, $orderId, AuditFixtures::client());
        } catch (PaymentRefused $e) {
            return $e->reason;
        }

        return 'cancelled';
    }
}
