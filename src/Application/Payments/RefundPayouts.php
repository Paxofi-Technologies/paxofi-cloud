<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\PaymentGateways;
use PaxofiCloud\Application\Contracts\RefundPayoutStore;

/**
 * Payments worker step for gateway refunds (THREAT-MODEL-PAYMENTS.md PY-27
 * to PY-29, PT-48 to PT-53).
 *
 * Submission is at most once: the store commits `submitted` before the one
 * gateway call, and nothing here ever calls the gateway's refund endpoint
 * again for the same refund. An unknown answer is followed by looking the
 * refund up (by its gateway ID, or by our refund ID in its note), on a
 * bounded schedule. With no final answer the amount stays held back (PS-2):
 * Billing hears at day 7, checks go on daily to day 30, and then two members
 * of staff say whether it was paid (Refunds::settle). Only the fetched
 * refund decides, and only when it names our transaction, amount and
 * currency. Billing hears about every failure.
 */
final readonly class RefundPayouts
{
    /** Seconds after submission at which a refund is checked (PY-28). */
    public const array SCHEDULE_SECONDS = [120, 600, 3600, 21_600, 86_400, 259_200, 604_800];
    /** The schedule (7), then days 8 to 30 (23); the table refuses more. */
    public const int MAX_CHECKS = 30;
    public const int MAX_SUBMISSIONS_PER_RUN = 5;
    public const int MAX_CHECKS_PER_RUN = 20;
    /** Unknown answers that still mean nothing was sent or created. */
    private const array NOTHING_SENT = ['unauthorised', 'permission_missing', 'credential_missing', 'credential_invalid'];

    public function __construct(
        private RefundPayoutStore $payouts,
        private PaymentGateways $gateways,
        private AuditTrail $audit,
        private Clock $clock,
        private Logger $logger,
        private RefundStaffNotices $notices,
        private ?ExternalRefunds $external = null,
    ) {
    }

    /** @return int refunds submitted or checked */
    public function runOnce(): int
    {
        $done = 0;
        foreach ($this->payouts->dueForSubmission(self::MAX_SUBMISSIONS_PER_RUN) as $refundId) {
            $this->submit($refundId);
            ++$done;
        }
        foreach ($this->payouts->dueForCheck($this->clock->now(), self::MAX_CHECKS_PER_RUN) as $payout) {
            $this->check($payout);
            ++$done;
        }
        // Payments §13: refunds made outside PaxofiCloud. Its failure never holds up our own payouts.
        try {
            $done += $this->external?->runOnce() ?? 0;
        } catch (\Throwable $e) {
            $this->logger->error('refunds.external_step_failed', ['error' => $e::class]);
        }

        return $done;
    }

    private function submit(string $refundId): void
    {
        $now = $this->clock->now();
        $payout = $this->payouts->claim($refundId, $now, $now->modify('+' . self::SCHEDULE_SECONDS[0] . ' seconds'));
        if ($payout === null) {
            return;
        }
        $this->audit->record(AuditEventType::REFUND_SUBMITTED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $payout->accountId, details: [
            'refund' => $payout->refundId,
            'payment' => $payout->attemptId,
            'gateway' => $payout->gateway->value,
            'amount_minor' => $payout->amount->minorUnits,
            'currency' => strtolower($payout->amount->currency->value),
        ]);

        try {
            $refund = $this->gateways->for($payout->gateway)->refund($payout);
        } catch (GatewayRefundRefused $e) {
            // A fixed reason code and the HTTP status only, never the gateway's words (PY-19).
            $this->failed($payout, $e->reason, $e->httpStatus);

            return;
        } catch (GatewayUnavailable $e) {
            if (in_array($e->reason, self::NOTHING_SENT, true)) {
                // RK-9: a key without the refund permission is told apart from a missing or refused key.
                $this->failed($payout, $e->reason === 'permission_missing' ? 'key_permission' : 'credential');

                return;
            }
            // PT-48: the refund may exist; it is looked up on the schedule, never sent again.
            $this->logger->warning('refunds.submit_unknown', ['refund' => $payout->refundId, 'gateway' => $payout->gateway->value, 'reason' => $e->reason]);

            return;
        } catch (\Throwable $e) {
            // Never the message: it may quote a gateway body (PY-19).
            $this->logger->error('refunds.submit_error', ['refund' => $payout->refundId, 'error' => $e::class]);

            return;
        }
        $this->follow($payout, $refund, recordId: true, justSubmitted: true);
    }

    private function check(RefundPayout $payout): void
    {
        $gateway = $this->gateways->for($payout->gateway);
        try {
            if ($payout->gatewayRefundId !== null) {
                $this->follow($payout, $gateway->refundStatus($payout->gatewayRefundId, $payout->amount->currency), recordId: false, justSubmitted: false);

                return;
            }
            $found = $gateway->refundsFor($payout->gatewayTransactionId, $payout->amount->currency);
        } catch (GatewayUnavailable $e) {
            $this->logger->warning('refunds.check_unavailable', ['refund' => $payout->refundId, 'gateway' => $payout->gateway->value, 'reason' => $e->reason]);
            $this->next($payout);

            return;
        } catch (\Throwable $e) {
            $this->logger->error('refunds.check_error', ['refund' => $payout->refundId, 'error' => $e::class]);
            $this->next($payout);

            return;
        }

        // PY-28: the lost submission, found by our refund ID in its note and the same amount.
        $ours = array_values(array_filter(
            $found ?? [],
            static fn (GatewayRefund $r): bool => $r->note !== null && str_contains($r->note, $payout->refundId) && $r->matches($payout),
        ));
        if (count($ours) !== 1) {
            $this->next($payout);

            return;
        }
        $this->follow($payout, $ours[0], recordId: true, justSubmitted: false);
    }

    /**
     * Acts on what the gateway says about our refund. A refund still pending
     * right after submission keeps the first check the claim scheduled.
     */
    private function follow(RefundPayout $payout, GatewayRefund $refund, bool $recordId, bool $justSubmitted): void
    {
        if (!$refund->matches($payout)) {
            // PT-49: a different transaction, amount or currency is never posted.
            $this->logger->error('refunds.gateway_mismatch', ['refund' => $payout->refundId, 'gateway' => $payout->gateway->value]);
            $this->failed($payout, 'gateway_mismatch');

            return;
        }
        if ($recordId) {
            $this->payouts->recordGatewayId($payout->refundId, $refund->gatewayRefundId);
        }
        match ($refund->status) {
            GatewayRefundStatus::Completed => $this->completed($payout),
            GatewayRefundStatus::Failed => $this->failed($payout, 'gateway_failed'),
            GatewayRefundStatus::Pending => $justSubmitted ? null : $this->next($payout),
        };
    }

    private function completed(RefundPayout $payout): void
    {
        try {
            $outcome = $this->payouts->complete($payout->refundId, $this->clock->now());
        } catch (\Throwable $e) {
            // The transaction rolled back; the refund is still submitted and is checked again.
            $this->logger->error('refunds.complete_error', ['refund' => $payout->refundId, 'error' => $e::class]);
            $this->next($payout);

            return;
        }
        if ($outcome === null) {
            return;
        }
        $this->audit->record(AuditEventType::REFUND_COMPLETED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $payout->accountId, details: [
            'refund' => $payout->refundId,
            'payment' => $payout->attemptId,
            'gateway' => $payout->gateway->value,
            'amount_minor' => $payout->amount->minorUnits,
            'currency' => strtolower($payout->amount->currency->value),
        ]);
    }

    private function failed(RefundPayout $payout, string $reason, ?int $httpStatus = null): void
    {
        $outcome = $this->payouts->fail($payout->refundId, $reason, $this->clock->now());
        if ($outcome === null) {
            return;
        }
        $context = ['refund' => $payout->refundId, 'gateway' => $payout->gateway->value, 'reason' => $reason];
        if ($httpStatus !== null) {
            $context['http_status'] = $httpStatus;
        }
        $this->logger->warning('refunds.payout_failed', $context);
        $details = [
            'refund' => $payout->refundId,
            'payment' => $payout->attemptId,
            'gateway' => $payout->gateway->value,
            'amount_minor' => $payout->amount->minorUnits,
            'currency' => strtolower($payout->amount->currency->value),
            'reason' => $reason,
        ];
        if ($httpStatus !== null) {
            $details['http_status'] = $httpStatus;
        }
        $this->audit->record(AuditEventType::REFUND_FAILED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $payout->accountId, details: $details);
        $this->notices->tell($outcome, 'payout_failed', null);
    }

    /**
     * PY-28, PS-2: the next check on the schedule, then daily to day 30, then
     * none. The refund stays `submitted`, so its amount is never spendable.
     */
    private function next(RefundPayout $payout): void
    {
        $now = $this->clock->now();
        $done = $payout->checks + 1;
        $scheduled = count(self::SCHEDULE_SECONDS);
        if ($done >= self::MAX_CHECKS) {
            $outcome = $this->payouts->endChecks($payout->refundId, $now);
            if ($outcome !== null) {
                $this->unanswered($payout, AuditEventType::REFUND_CHECKS_ENDED);
                $this->notices->tell($outcome, 'payout_needs_decision', null);
            }

            return;
        }
        $offset = $done < $scheduled ? self::SCHEDULE_SECONDS[$done] : ($done - $scheduled + 8) * 86_400;
        // A reopened refund was submitted long ago: never due again at once.
        $nextAt = max($payout->submittedAt->modify('+' . $offset . ' seconds'), $now->modify('+' . self::SCHEDULE_SECONDS[0] . ' seconds'));
        $outcome = $this->payouts->reschedule($payout->refundId, $done, $nextAt);
        if ($outcome !== null && $done === $scheduled) {
            $this->unanswered($payout, AuditEventType::REFUND_UNANSWERED);
            $this->notices->tell($outcome, 'payout_unanswered', null);
        }
    }

    private function unanswered(RefundPayout $payout, string $type): void
    {
        $this->logger->warning('refunds.unanswered', ['refund' => $payout->refundId, 'gateway' => $payout->gateway->value]);
        $this->audit->record($type, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $payout->accountId, details: [
            'refund' => $payout->refundId,
            'payment' => $payout->attemptId,
            'gateway' => $payout->gateway->value,
            'amount_minor' => $payout->amount->minorUnits,
            'currency' => strtolower($payout->amount->currency->value),
        ]);
    }
}
