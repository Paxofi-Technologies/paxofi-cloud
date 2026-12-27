<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Payments\AttemptToVerify;
use PaxofiCloud\Application\Payments\PaymentNotices;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentAttemptState;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\InMemoryPaymentAttemptStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md PY-12, PT-25, PT-26: who hears about credited and mismatched payments. */
final class PaymentNoticesTest extends TestCase
{
    private const string ATTEMPT = 'ffffffffffffffffffffffffffffffff';

    private InMemoryPaymentAttemptStore $attempts;
    private InMemoryStaffDirectory $staff;
    private RecordingOutbox $outbox;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->attempts = new InMemoryPaymentAttemptStore();
        $this->attempts->notices[self::ATTEMPT] = ['invoice_number' => 'PXC-2026-000042', 'fee_minor' => 0, 'owner_email' => 'ada@example.ng', 'owner_name' => 'Ada Obi'];
        $this->staff = new InMemoryStaffDirectory();
        $this->outbox = new RecordingOutbox();
        $this->logger = new RecordingLogger();
    }

    private function member(string $id, string $email, string $status, StaffRole ...$roles): void
    {
        $this->staff->add($id, $status, ...$roles);
        $this->staff->profiles[$id] = ['email' => $email, 'full_name' => 'Staff ' . substr($id, 0, 2)];
    }

    private function notices(?EmailOutbox $outbox = null): PaymentNotices
    {
        return new PaymentNotices($this->attempts, $this->staff, $outbox ?? $this->outbox, $this->logger);
    }

    private static function attempt(): AttemptToVerify
    {
        return new AttemptToVerify(
            self::ATTEMPT,
            'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            PaymentReference::fromString('PXC-01JC0000000000000000000000'),
            Gateway::Paystack,
            Money::of(1_234_500, 'NGN'),
            PaymentAttemptState::Pending,
            1,
            new \DateTimeImmutable('2026-12-01T10:00:00Z'),
        );
    }

    /** @return list<array{string, string}> */
    private function sent(): array
    {
        return array_map(static fn (array $q): array => [$q['to'], $q['template']], $this->outbox->queued);
    }

    /** TF-8: the owner gets the receipt with the fee apart; Billing gets nothing. */
    public function testATopUpGivesTheOwnerAReceipt(): void
    {
        $this->member('b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1', 'bola@paxofi.com', 'active', StaffRole::Billing);
        $this->attempts->notices[self::ATTEMPT] = ['invoice_number' => 'PXT-2026-000001', 'fee_minor' => 34_500, 'owner_email' => 'ada@example.ng', 'owner_name' => 'Ada Obi'];

        $this->notices()->toppedUp(self::attempt());

        self::assertSame([['ada@example.ng', EmailTemplates::CREDIT_ADDED]], $this->sent());
        $parameters = $this->outbox->queued[0]['parameters'];
        self::assertSame(['1200000', '34500', '1234500'], [$parameters['credit_minor'] ?? null, $parameters['fee_minor'] ?? null, $parameters['paid_minor'] ?? null]);
    }

    /** E-19: the owner gets the receipt with the fee apart; Billing gets nothing. */
    public function testAPaidInvoiceGivesTheOwnerAReceipt(): void
    {
        $this->member('b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1', 'bola@paxofi.com', 'active', StaffRole::Billing);
        $this->attempts->notices[self::ATTEMPT] = ['invoice_number' => 'PXC-2026-000042', 'fee_minor' => 34_500, 'owner_email' => 'ada@example.ng', 'owner_name' => 'Ada Obi'];

        $this->notices()->received(self::attempt());

        self::assertSame([['ada@example.ng', EmailTemplates::PAYMENT_RECEIVED]], $this->sent());
        $parameters = $this->outbox->queued[0]['parameters'];
        self::assertSame(['1200000', '34500', '1234500'], [$parameters['invoice_minor'] ?? null, $parameters['fee_minor'] ?? null, $parameters['paid_minor'] ?? null]);

        $this->attempts->notices[self::ATTEMPT]['owner_email'] = null;
        $this->notices()->received(self::attempt());
        self::assertCount(1, $this->outbox->queued);
        self::assertContains('payments.notice_no_owner', array_column($this->logger->records, 'message'));
    }

    public function testOnlyActiveBillingStaffAreTold(): void
    {
        $this->member('b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1', 'bola@paxofi.com', 'active', StaffRole::Billing);
        $this->member('b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2', 'gone@paxofi.com', 'disabled', StaffRole::Billing);
        $this->member('c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1', 'cat@paxofi.com', 'active', StaffRole::Catalogue);

        $this->notices()->credited(self::attempt(), Money::of(1_234_500, 'NGN'));

        self::assertSame([['ada@example.ng', EmailTemplates::PAYMENT_CREDITED], ['bola@paxofi.com', EmailTemplates::BILLING_PAYMENT_REVIEW]], $this->sent());
    }

    public function testWithNobodyInBillingTheStaffManagersAreTold(): void
    {
        $this->member('d1d1d1d1d1d1d1d1d1d1d1d1d1d1d1d1', 'ceo@paxofi.com', 'active', StaffRole::SecurityAdmin);

        $this->notices()->credited(self::attempt(), Money::of(1_234_500, 'NGN'));

        self::assertSame([['ada@example.ng', EmailTemplates::PAYMENT_CREDITED], ['ceo@paxofi.com', EmailTemplates::BILLING_PAYMENT_REVIEW]], $this->sent());
    }

    public function testNoCustomerEmailWhenTheGatewayReportedNoAmount(): void
    {
        $this->member('b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1', 'bola@paxofi.com', 'active', StaffRole::Billing);

        $this->notices()->mismatched(self::attempt(), null);

        self::assertSame([['bola@paxofi.com', EmailTemplates::BILLING_PAYMENT_REVIEW]], $this->sent());
        self::assertSame('0', $this->outbox->queued[0]['parameters']['paid_minor']);
    }

    public function testAnOwnerWhoIsNotActiveGetsNoEmailButBillingStillDoes(): void
    {
        $this->member('b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1', 'bola@paxofi.com', 'active', StaffRole::Billing);
        $this->attempts->notices[self::ATTEMPT]['owner_email'] = null;

        $this->notices()->credited(self::attempt(), Money::of(1_234_500, 'NGN'));

        self::assertSame([['bola@paxofi.com', EmailTemplates::BILLING_PAYMENT_REVIEW]], $this->sent());
        self::assertContains('payments.notice_no_owner', array_column($this->logger->records, 'message'));
    }

    /** PT-26: a mail failure is logged and never thrown back into the money path. */
    public function testAFailingOutboxIsLoggedNotThrown(): void
    {
        $this->member('b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1', 'bola@paxofi.com', 'active', StaffRole::Billing);
        $broken = new class implements EmailOutbox {
            public function enqueue(EmailAddress $to, string $template, array $parameters): string
            {
                throw new \RuntimeException('outbox down: secret detail');
            }
        };

        $this->notices($broken)->credited(self::attempt(), Money::of(1_234_500, 'NGN'));

        $failures = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['message'] === 'payments.notice_failed'));
        self::assertCount(2, $failures);
        self::assertStringNotContainsString('secret detail', (string) json_encode($this->logger->records));
    }
}
