<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\PaymentAttemptStore;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * Emails about money that did not simply pay an invoice
 * (THREAT-MODEL-PAYMENTS.md PY-12, PT-25, PT-26): a payment credited to the
 * account because its invoice was no longer unpaid, and a payment whose
 * amount or currency did not match. The account owner and Billing are told.
 * Money added to account credit (TF-8) and a paid invoice (E-19) give the
 * owner a receipt.
 *
 * Called by the payments worker only after the money is committed, and only
 * by the single winner of the attempt's conditional update, so each notice
 * is sent once. Best effort: a failure is logged and never undoes the money;
 * the audit event stays the record. Parameters are the invoice number, our
 * PXC reference, a gateway code and amounts in minor units, never anything
 * the customer typed beyond their name.
 */
final readonly class PaymentNotices
{
    public const string CREDITED = 'credited';
    public const string MISMATCH = 'mismatch';
    public const string UNANSWERED = 'unanswered';
    public const string UNANSWERED_CLOSED = 'unanswered_closed';
    private const string TOPPED_UP = 'topped_up';
    private const string RECEIVED = 'received';

    public function __construct(
        private PaymentAttemptStore $attempts,
        private StaffDirectory $staff,
        private EmailOutbox $outbox,
        private Logger $logger,
    ) {
    }

    public function credited(AttemptToVerify $attempt, Money $paid): void
    {
        $this->send($attempt, self::CREDITED, EmailTemplates::PAYMENT_CREDITED, $paid);
    }

    /** TF-8: the receipt for money added to account credit, to the account owner only; nothing here needs Billing. */
    public function toppedUp(AttemptToVerify $attempt): void
    {
        $this->receipt($attempt, self::TOPPED_UP, EmailTemplates::CREDIT_ADDED, 'credit_minor');
    }

    /** E-19: the payment settled its invoice; to the account owner only. */
    public function received(AttemptToVerify $attempt): void
    {
        $this->receipt($attempt, self::RECEIVED, EmailTemplates::PAYMENT_RECEIVED, 'invoice_minor');
    }

    private function receipt(AttemptToVerify $attempt, string $kind, string $template, string $netName): void
    {
        try {
            $details = $this->attempts->noticeDetails($attempt->id);
            if ($details === null || $details['owner_email'] === null) {
                $this->logger->warning('payments.notice_no_owner', ['payment' => $attempt->id, 'kind' => $kind]);

                return;
            }
            $this->outbox->enqueue(new EmailAddress($details['owner_email']), $template, [
                'name' => $details['owner_name'],
                'invoice' => $details['invoice_number'],
                'reference' => $attempt->reference->value,
                'gateway' => $attempt->gateway->value,
                $netName => (string) ($attempt->amount->minorUnits - $details['fee_minor']),
                'fee_minor' => (string) $details['fee_minor'],
                'paid_minor' => (string) $attempt->amount->minorUnits,
                'paid_currency' => $attempt->amount->currency->value,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('payments.notice_failed', ['payment' => $attempt->id, 'kind' => $kind, 'error' => $e::class]);
        }
    }

    /** No customer email when the gateway reported no amount: nothing was received that they need to hear about. */
    public function mismatched(AttemptToVerify $attempt, ?Money $paid): void
    {
        $this->send($attempt, self::MISMATCH, $paid === null || $paid->minorUnits <= 0 ? null : EmailTemplates::PAYMENT_AMOUNT_MISMATCH, $paid);
    }

    /** PS-1: the gateway gave no answer; Billing only, because we do not know whether the customer paid. */
    public function unanswered(AttemptToVerify $attempt, bool $closed): void
    {
        $this->send($attempt, $closed ? self::UNANSWERED_CLOSED : self::UNANSWERED, null, null);
    }

    private function send(AttemptToVerify $attempt, string $kind, ?string $customerTemplate, ?Money $paid): void
    {
        try {
            $details = $this->attempts->noticeDetails($attempt->id);
        } catch (\Throwable $e) {
            $this->logger->error('payments.notice_failed', ['payment' => $attempt->id, 'kind' => $kind, 'error' => $e::class]);

            return;
        }
        if ($details === null) {
            return;
        }
        $parameters = [
            'invoice' => $details['invoice_number'],
            'reference' => $attempt->reference->value,
            'paid_minor' => $paid === null ? '0' : (string) $paid->minorUnits,
            'paid_currency' => $paid === null ? $attempt->amount->currency->value : $paid->currency->value,
            'expected_minor' => (string) $attempt->amount->minorUnits,
            'expected_currency' => $attempt->amount->currency->value,
        ];

        if ($customerTemplate !== null) {
            if ($details['owner_email'] === null) {
                $this->logger->warning('payments.notice_no_owner', ['payment' => $attempt->id, 'kind' => $kind]);
            } else {
                $this->enqueue($details['owner_email'], $customerTemplate, ['name' => $details['owner_name']] + $parameters, $attempt, $kind);
            }
        }

        $billing = $this->staff->activeHoldersOf([StaffRole::Billing]);
        if ($billing === []) {
            // Nobody holds Billing yet: the staff managers must hear about it instead (PT-26).
            $billing = $this->staff->activeHoldersOf(array_values(array_filter(
                StaffRole::cases(),
                static fn (StaffRole $r): bool => in_array(Permission::StaffManage, $r->permissions(), true),
            )));
        }
        foreach ($billing as $member) {
            $this->enqueue($member['email'], EmailTemplates::BILLING_PAYMENT_REVIEW, ['name' => $member['full_name'], 'kind' => $kind, 'gateway' => $attempt->gateway->value] + $parameters, $attempt, $kind);
        }
    }

    /** @param array<string, string> $parameters */
    private function enqueue(string $email, string $template, array $parameters, AttemptToVerify $attempt, string $kind): void
    {
        try {
            $this->outbox->enqueue(new EmailAddress($email), $template, $parameters);
        } catch (\Throwable $e) {
            $this->logger->error('payments.notice_failed', ['payment' => $attempt->id, 'kind' => $kind, 'template' => $template, 'error' => $e::class]);
        }
    }
}
