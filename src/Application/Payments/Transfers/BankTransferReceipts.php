<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\Transfers;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\BankTransferGateway;
use PaxofiCloud\Application\Contracts\BankTransferStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Payments\AttemptToVerify;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\PaymentNotices;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentAttemptState;
use PaxofiCloud\Domain\Payments\PaymentReference;

/**
 * Payments worker step (THREAT-MODEL-PAYMENTS.md BT-5 to BT-10): asks
 * Paystack about each transfer a webhook or the nightly comparison recorded,
 * and credits it only on Paystack's own answer. Like PaymentVerifier, a
 * webhook never moves money; it only makes this check due.
 */
final readonly class BankTransferReceipts
{
    /** Seconds after the transfer was recorded at which it is checked (BT-10). */
    public const array SCHEDULE_SECONDS = [0, 60, 600, 3600, 21_600, 86_400];
    public const int MAX_PER_RUN = 20;

    public function __construct(
        private BankTransferStore $transfers,
        private BankTransferGateway $gateway,
        private AuditTrail $audit,
        private Clock $clock,
        private Logger $logger,
        private PaymentNotices $notices,
        private TransferAlerts $alerts,
    ) {
    }

    /** @return int transfers checked */
    public function runOnce(): int
    {
        $due = $this->transfers->dueTransfers($this->clock->now(), self::MAX_PER_RUN);
        foreach ($due as $transfer) {
            $this->check($transfer);
        }

        return count($due);
    }

    private function check(TransferToCheck $transfer): void
    {
        try {
            $verification = $this->gateway->verifyTransfer($transfer->reference);
        } catch (GatewayUnavailable $e) {
            $this->logger->warning('payments.transfer_verify_unavailable', ['transfer' => $transfer->id, 'reason' => $e->reason]);
            $this->next($transfer, 'unanswered');

            return;
        } catch (\Throwable $e) {
            $this->logger->error('payments.transfer_verify_error', ['transfer' => $transfer->id, 'error' => $e::class]);
            $this->next($transfer, 'unanswered');

            return;
        }
        if ($verification->reference !== $transfer->reference) {
            $this->next($transfer, 'unanswered');

            return;
        }
        if ($verification->outcome !== PaymentOutcome::Succeeded) {
            // Paystack reports a transfer only once it completed, so this is usually a payment that is not a transfer at all.
            $this->next($transfer, 'not_success');

            return;
        }
        try {
            $placement = $this->transfers->place($transfer->id, $verification, $this->clock->now());
        } catch (\Throwable $e) {
            // The transaction rolled back; check again on the schedule.
            $this->logger->error('payments.transfer_record_error', ['transfer' => $transfer->id, 'error' => $e::class]);
            $this->next($transfer, 'unanswered');

            return;
        }
        $this->placed($transfer, $verification, $placement);
    }

    private function placed(TransferToCheck $transfer, TransferVerification $verification, TransferPlacement $placement): void
    {
        $amount = $verification->amount;
        if ($placement->outcome === TransferPlacement::ALREADY || $amount === null) {
            return;
        }
        if ($placement->outcome === TransferPlacement::UNPLACED) {
            $this->logger->warning('payments.transfer_unplaced', ['transfer' => $transfer->id, 'reason' => $placement->reason]);
            $this->audit->record(AuditEventType::PAYMENT_TRANSFER_UNPLACED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $placement->accountId, details: [
                'transfer' => $transfer->id,
                'gateway' => 'paystack',
                'reason' => $placement->reason ?? 'unknown',
                'amount_minor' => $amount->minorUnits,
                'currency' => strtolower($amount->currency->value),
            ]);
            $this->alerts->unplaced($transfer->id, $transfer->reference, $placement->reason ?? 'unknown');

            return;
        }
        $attemptId = $placement->attemptId ?? '';
        $accountId = $placement->accountId ?? '';
        $this->audit->record(AuditEventType::PAYMENT_TOPPED_UP, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $accountId, details: [
            'payment' => $attemptId,
            'gateway' => 'paystack',
            'via' => 'transfer',
            'transfer' => $transfer->id,
            'amount_minor' => $amount->minorUnits,
            'currency' => strtolower($amount->currency->value),
        ]);
        $reference = PaymentReference::tryFrom($placement->attemptReference ?? '');
        if ($reference !== null) {
            $this->notices->toppedUp(new AttemptToVerify($attemptId, $accountId, $reference, Gateway::Paystack, $amount, PaymentAttemptState::Succeeded, 0, $this->clock->now()));
        }
        if ($placement->overLimit) {
            // BT-7: the money is credited; Billing looks at why so much came in.
            $this->alerts->overLimit($accountId);
        }
    }

    private function next(TransferToCheck $transfer, string $reason): void
    {
        $done = $transfer->checks + 1;
        $now = $this->clock->now();
        if ($done >= count(self::SCHEDULE_SECONDS)) {
            if ($this->transfers->unresolved($transfer->id, $transfer->checks, $reason, $now)) {
                $this->audit->record(AuditEventType::PAYMENT_TRANSFER_UNRESOLVED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), details: [
                    'transfer' => $transfer->id,
                    'gateway' => 'paystack',
                    'reason' => $reason,
                ]);
                $this->alerts->unresolved($transfer->id, $transfer->reference, $reason);
            }

            return;
        }
        $this->transfers->rescheduled($transfer->id, $transfer->checks, $transfer->receivedAt->modify('+' . self::SCHEDULE_SECONDS[$done] . ' seconds'), $now);
    }
}
