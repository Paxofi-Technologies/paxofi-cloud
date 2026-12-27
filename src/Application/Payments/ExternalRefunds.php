<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\ExternalRefundStore;
use PaxofiCloud\Application\Contracts\PaymentGateways;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * Payments worker step: refunds made outside PaxofiCloud, such as in a
 * gateway dashboard (THREAT-MODEL-PAYMENTS.md §13, ER-1 to ER-6, PT-62 to
 * PT-67).
 *
 * A refund webhook only schedules a check; the gateway's own refund list for
 * the transaction decides. A refund there that is not one of ours is
 * recorded, audited and reported to Billing. Nothing is posted to the
 * ledger and no invoice changes: a person reconciles it (R-12).
 */
final readonly class ExternalRefunds
{
    public const int MAX_CHECKS_PER_RUN = 10;
    /** Seconds after each check at which a payment with an unfinished outside refund is looked at again (ER-3). */
    public const array FOLLOW_UP_SECONDS = [3600, 21_600, 86_400, 259_200];
    /** Our refunds that may be on the gateway without their gateway ID stored yet (PY-27, PY-28). */
    private const array IN_FLIGHT = ['approved', 'submitted'];

    public function __construct(
        private ExternalRefundStore $store,
        private PaymentGateways $gateways,
        private StaffDirectory $staff,
        private EmailOutbox $outbox,
        private AuditTrail $audit,
        private Clock $clock,
        private Logger $logger,
    ) {
    }

    /** @return int payments checked */
    public function runOnce(): int
    {
        $done = 0;
        foreach ($this->store->dueChecks($this->clock->now(), self::MAX_CHECKS_PER_RUN) as $check) {
            $checksDone = $check->checksDone + 1;
            $started = $this->clock->now();
            $error = null;
            try {
                [$follow, $result] = $this->check($check);
            } catch (\Throwable $e) {
                // A failed lookup is tried again on the follow-up schedule; ER-8 keeps a short reason code, never the message.
                $error = $e instanceof GatewayUnavailable ? $e->reason : 'error';
                $this->logger->warning('refunds.external_check_failed', ['payment' => $check->attemptId, 'error' => $e instanceof GatewayUnavailable ? $e->reason : $e::class]);
                $follow = true;
                $result = 'failed';
            }
            $next = $follow && $checksDone <= count(self::FOLLOW_UP_SECONDS)
                ? $this->clock->now()->modify('+' . self::FOLLOW_UP_SECONDS[$checksDone - 1] . ' seconds')
                : null;
            $this->store->reschedule($check->attemptId, min($checksDone, count(self::FOLLOW_UP_SECONDS) + 1), $next, $result, $error, $started);
            ++$done;
        }

        return $done;
    }

    /** @return array{bool, 'none'|'found'|'unverifiable'|'no_transaction'} whether to look again, and the outcome (ER-8) */
    private function check(ExternalRefundCheck $check): array
    {
        if ($check->gatewayTransactionId === null) {
            return [false, 'no_transaction'];
        }
        $listed = $this->gateways->for($check->gateway)->refundsFor($check->gatewayTransactionId, $check->currency);
        $ours = $this->store->ourRefunds($check->attemptId);
        if ($listed === null) {
            $this->unverified($check, $ours);

            return [false, 'unverifiable'];
        }

        $ourGatewayIds = [];
        $ourIds = [];
        $waiting = [];
        foreach ($ours as $refund) {
            $ourIds[] = $refund['id'];
            if ($refund['gateway_refund_id'] !== null) {
                $ourGatewayIds[] = $refund['gateway_refund_id'];
            } elseif (in_array($refund['state'], self::IN_FLIGHT, true)) {
                $waiting[] = $refund['amount_minor'];
            }
        }

        $follow = false;
        $found = false;
        foreach ($listed as $refund) {
            if ($refund->gatewayTransactionId !== null && $refund->gatewayTransactionId !== $check->gatewayTransactionId) {
                continue;
            }
            if (in_array($refund->gatewayRefundId, $ourGatewayIds, true) || self::namesOneOf($refund->note, $ourIds)) {
                if (!$this->paidTwice($refund, $ours)) {
                    $this->reopen($check, $refund, $ours);
                    continue;
                }
                // PS-2: an earlier try was paid after a later one was booked: more money out, reported like an outside refund.
            }
            if ($refund->amount === null || $refund->amount->currency !== $check->currency || $refund->amount->minorUnits <= 0) {
                $this->logger->warning('refunds.external_unreadable', ['payment' => $check->attemptId, 'gateway_refund' => $refund->gatewayRefundId]);
                continue;
            }
            if (in_array($refund->amount->minorUnits, $waiting, true)) {
                // PT-66: possibly our own refund whose gateway ID PY-28 has not stored yet; look again later.
                $follow = true;
                continue;
            }
            $found = true;
            if ($this->store->record($check, $refund, $this->clock->now()) === 'new') {
                $this->detected($check, $refund);
            }
            if ($refund->status === GatewayRefundStatus::Pending) {
                $follow = true;
            }
        }

        return [$follow, $found ? 'found' : 'none'];
    }

    /** @param list<string> $ids */
    private static function namesOneOf(?string $note, array $ids): bool
    {
        if ($note === null) {
            return false;
        }
        foreach ($ids as $id) {
            if (str_contains($note, $id)) {
                return true;
            }
        }

        return false;
    }

    private function detected(ExternalRefundCheck $check, GatewayRefund $refund): void
    {
        $amount = $refund->amount ?? throw new \LogicException('An outside refund always has an amount.');
        $this->audit->record(AuditEventType::REFUND_EXTERNAL_DETECTED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $check->accountId, details: [
            'payment' => $check->attemptId,
            'gateway' => $check->gateway->value,
            'gateway_refund' => $refund->gatewayRefundId,
            'amount_minor' => $amount->minorUnits,
            'currency' => strtolower($amount->currency->value),
            'status' => $refund->status->value,
        ]);
        $this->tellBilling($check, [
            'kind' => 'detected',
            'amount_minor' => (string) $amount->minorUnits,
            'currency' => $amount->currency->value,
            'status' => $refund->status->value,
            'gateway_refund_id' => $refund->gatewayRefundId,
        ]);
    }

    /**
     * Flutterwave cannot be looked up (ER-2): a refund webhook on a payment
     * with no refund of ours in flight is reported, without an amount.
     *
     * @param list<array{id: string, state: string, amount_minor: int, gateway_refund_id: ?string}> $ours
     */
    private function unverified(ExternalRefundCheck $check, array $ours): void
    {
        foreach ($ours as $refund) {
            if (in_array($refund['state'], self::IN_FLIGHT, true)) {
                return;
            }
        }
        if (!$this->store->claimUnverifiedAlert($check->attemptId, $this->clock->now())) {
            return;
        }
        $this->audit->record(AuditEventType::REFUND_EXTERNAL_UNVERIFIED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $check->accountId, details: [
            'payment' => $check->attemptId,
            'gateway' => $check->gateway->value,
        ]);
        $this->tellBilling($check, ['kind' => 'unverified']);
    }

    /**
     * PS-2: whether this is a second completed payout of a refund already booked under another gateway ID.
     *
     * @param list<array{id: string, state: string, amount_minor: int, gateway_refund_id: ?string}> $ours
     */
    private function paidTwice(GatewayRefund $refund, array $ours): bool
    {
        if ($refund->status !== GatewayRefundStatus::Completed || in_array($refund->gatewayRefundId, array_column($ours, 'gateway_refund_id'), true)) {
            return false;
        }
        foreach ($ours as $our) {
            if ($our['state'] === 'completed' && $our['gateway_refund_id'] !== null && self::namesOneOf($refund->note, [$our['id']])) {
                return true;
            }
        }

        return false;
    }

    /**
     * PS-2: one of our refunds recorded as failed is completed at the gateway. It is held back and
     * checked again at once; the normal check books it.
     *
     * @param list<array{id: string, state: string, amount_minor: int, gateway_refund_id: ?string}> $ours
     */
    private function reopen(ExternalRefundCheck $check, GatewayRefund $refund, array $ours): void
    {
        if ($refund->status !== GatewayRefundStatus::Completed || $refund->amount === null || $refund->amount->currency !== $check->currency) {
            return;
        }
        foreach ($ours as $our) {
            if ($our['state'] !== 'failed' || $our['amount_minor'] !== $refund->amount->minorUnits
                || ($our['gateway_refund_id'] !== $refund->gatewayRefundId && !self::namesOneOf($refund->note, [$our['id']]))) {
                continue;
            }
            if ($this->store->reopenOurs($our['id'], $refund->gatewayRefundId, $this->clock->now())) {
                $this->logger->error('refunds.paid_after_failure', ['refund' => $our['id'], 'gateway' => $check->gateway->value]);
                $this->audit->record(AuditEventType::REFUND_REOPENED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $check->accountId, details: [
                    'refund' => $our['id'],
                    'payment' => $check->attemptId,
                    'gateway' => $check->gateway->value,
                    'gateway_refund' => $refund->gatewayRefundId,
                    'amount_minor' => $refund->amount->minorUnits,
                    'currency' => strtolower($refund->amount->currency->value),
                ]);
                $this->tellBilling($check, ['kind' => 'reopened', 'amount_minor' => (string) $refund->amount->minorUnits, 'currency' => $refund->amount->currency->value]);
            }

            return;
        }
    }

    /**
     * Billing and the staff managers, as for our own refunds (PY-29). Best effort.
     *
     * @param array<string, string> $parameters
     */
    private function tellBilling(ExternalRefundCheck $check, array $parameters): void
    {
        try {
            $roles = array_values(array_filter(
                StaffRole::cases(),
                static fn (StaffRole $r): bool => $r === StaffRole::Billing || in_array(Permission::StaffManage, $r->permissions(), true),
            ));
            foreach ($this->staff->activeHoldersOf($roles) as $member) {
                $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::BILLING_EXTERNAL_REFUND, [
                    'name' => $member['full_name'],
                    'invoice' => $check->invoiceNumber,
                    'gateway' => $check->gateway->value,
                ] + $parameters);
            }
        } catch (\Throwable $e) {
            $this->logger->error('refunds.external_notice_failed', ['payment' => $check->attemptId, 'error' => $e::class]);
        }
    }
}
