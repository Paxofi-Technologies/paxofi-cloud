<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Payments\OrderCancellation;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryBillingStore;
use PaxofiCloud\Tests\Support\InMemoryInvoiceExpiryStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PaxofiCloud\Domain\Identity\CustomerRole;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md PY-16, PT-23, PT-24; CRT-006, ORD-006: the owner cancels an unpaid order. */
final class OrderCancellationTest extends TestCase
{
    private const string ACCOUNT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OTHER_ACCOUNT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string OWNER = '11111111111111111111111111111111';
    private const string MEMBER = '22222222222222222222222222222222';
    private const string ORDER = 'cccccccccccccccccccccccccccccccc';
    private const string INVOICE = 'dddddddddddddddddddddddddddddddd';

    private InMemoryInvoiceExpiryStore $invoices;
    private InMemoryBillingStore $billing;
    private ScriptedRateLimiter $limiter;
    private InMemoryAuditLog $audit;

    protected function setUp(): void
    {
        $this->invoices = new InMemoryInvoiceExpiryStore();
        // Not yet past expiry: a customer may cancel at any time while it is unpaid.
        $this->invoices->add(self::INVOICE, self::ORDER, self::ACCOUNT, new \DateTimeImmutable('2026-12-10T10:00:00Z'));
        $this->billing = new InMemoryBillingStore();
        $this->billing->owners[self::ACCOUNT] = self::OWNER;
        $this->billing->owners[self::OTHER_ACCOUNT] = self::MEMBER;
        $this->limiter = new ScriptedRateLimiter();
        $this->audit = new InMemoryAuditLog();
    }

    private function cancel(string $identity = self::OWNER, string $account = self::ACCOUNT, string $order = self::ORDER): void
    {
        (new OrderCancellation(
            $this->invoices,
            $this->billing,
            $this->limiter,
            AuditFixtures::trail($this->audit),
            new MutableClock(new \DateTimeImmutable('2026-12-08T10:00:00Z')),
        ))->cancel($identity, $account, $order, ClientContext::ip('192.0.2.10'));
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (PaymentRefused $e) {
            return $e->reason;
        }
        self::fail('Expected a refusal.');
    }

    public function testTheOwnerCancelsAnUnpaidOrderAndTheInvoiceIsReversed(): void
    {
        $this->cancel();

        self::assertSame('cancelled', $this->invoices->invoices[self::INVOICE]['status']);
        self::assertSame([self::INVOICE], $this->invoices->reversed);
        self::assertSame([AuditEventType::ORDER_CANCELLED], $this->audit->types());
        self::assertSame(self::ORDER, $this->audit->events[0]->details['order']);
    }

    /** PT-23: never under a payment that is on its way. */
    public function testAnOpenPaymentAttemptBlocksTheCancel(): void
    {
        $this->invoices->invoices[self::INVOICE]['open'] = true;

        self::assertSame(PaymentRefused::PAYMENT_IN_PROGRESS, $this->refusal(fn () => $this->cancel()));
        self::assertSame('unpaid', $this->invoices->invoices[self::INVOICE]['status']);
        self::assertSame([], $this->invoices->reversed);
        self::assertSame([AuditEventType::ORDER_CANCEL_REFUSED], $this->audit->types());
    }

    public function testAPaidOrderCannotBeCancelled(): void
    {
        $this->invoices->paidConcurrently = self::INVOICE;

        self::assertSame(PaymentRefused::NOT_CANCELLABLE, $this->refusal(fn () => $this->cancel()));
        self::assertSame('paid', $this->invoices->invoices[self::INVOICE]['status']);
    }

    public function testCancellingTwiceIsRefusedAndReversesOnce(): void
    {
        $this->cancel();

        self::assertSame(PaymentRefused::NOT_CANCELLABLE, $this->refusal(fn () => $this->cancel()));
        self::assertSame([self::INVOICE], $this->invoices->reversed);
    }

    /** PT-24: another account's order is simply not found. */
    public function testAnotherAccountsOrderIsNotFound(): void
    {
        self::assertSame(PaymentRefused::ORDER_NOT_FOUND, $this->refusal(fn () => $this->cancel(self::MEMBER, self::OTHER_ACCOUNT)));
        self::assertSame('unpaid', $this->invoices->invoices[self::INVOICE]['status']);
    }

    public function testOnlyTheOwnerMayCancel(): void
    {
        self::assertSame(PaymentRefused::NOT_OWNER, $this->refusal(fn () => $this->cancel(self::MEMBER)));
        self::assertSame('unpaid', $this->invoices->invoices[self::INVOICE]['status']);
        self::assertSame([], $this->limiter->hits, 'a non-owner does not spend the owner\'s allowance');
    }

    /** THREAT-MODEL-IDENTITY §6.33: an admin may cancel; billing, technical and read-only may not. */
    public function testTheRoleMatrixDecidesWhoMayCancel(): void
    {
        foreach ([CustomerRole::Billing, CustomerRole::Technical, CustomerRole::ReadOnly] as $role) {
            $this->billing->members[self::ACCOUNT][self::MEMBER] = $role;
            self::assertSame(PaymentRefused::NOT_OWNER, $this->refusal(fn () => $this->cancel(self::MEMBER)), $role->value);
        }
        $this->billing->members[self::ACCOUNT][self::MEMBER] = CustomerRole::Admin;
        $this->cancel(self::MEMBER);
        self::assertSame('cancelled', $this->invoices->invoices[self::INVOICE]['status']);
    }

    public function testCancelsAreRateLimitedPerAccount(): void
    {
        for ($i = 0; $i < OrderCancellation::CANCELS_PER_HOUR; $i++) {
            $this->refusal(fn () => $this->cancel(order: 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee'));
        }

        self::assertSame(PaymentRefused::TOO_MANY, $this->refusal(fn () => $this->cancel()));
        self::assertSame('unpaid', $this->invoices->invoices[self::INVOICE]['status']);
    }
}
