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
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\RefundStore;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Payments\RefundDestination;
use PaxofiCloud\Domain\Payments\RefundPolicy;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Domain\Payments\RefundState;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Staff refunds (THREAT-MODEL-PAYMENTS.md PY-22 to PY-26, PT-39 to PT-47).
 * `billing.refund.issue` requests; `billing.refund.approve` approves or
 * rejects, never their own request. Every request and decision needs the
 * member's fresh authenticator code (5 tries per 15 minutes), and a member
 * makes at most 20 refund writes an hour. The store re-checks the money
 * under a lock; this class checks who and what was asked, records it and
 * tells people. The internal note never leaves the admin console.
 */
final readonly class Refunds
{
    public const int NOTE_MAX = 500;
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    private const int WRITES_PER_HOUR = 20;
    private const int LIST_LIMIT = 100;
    private const array REQUEST_FIELDS = ['amount_minor', 'code', 'destination', 'note', 'payment_reference', 'reason'];
    private const array DECISION_FIELDS = ['code', 'refund_id'];
    private const array SETTLE_FIELDS = ['code', 'paid', 'refund_id'];
    private const array RECORD_FIELDS = ['code', 'gateway', 'gateway_refund_id', 'note', 'reason'];

    /** @param \Closure(string, string, ClientContext): bool $verifyCode staff ID, authenticator or recovery code or passkey token, client (§6.28, §6.29) */
    public function __construct(
        private StaffAuthorizer $authorizer,
        private RefundStore $refunds,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private Clock $clock,
        private AuditTrail $audit,
        private StaffDirectory $staff,
        private EmailOutbox $outbox,
        private Logger $logger,
    ) {
    }

    /**
     * @return array{can_approve: bool, threshold_minor: array<string, int>, reasons: list<array{code: string, label: string}>, refunds: list<array<string, mixed>>}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function list(string $staffId, ClientContext $client, ?string $state): array
    {
        $principal = $this->authorizer->authorize($staffId, Permission::RefundIssue, $client);
        $filter = null;
        if ($state !== null && $state !== '') {
            $filter = RefundState::tryFrom($state) ?? throw new RefundRefused(RefundRefused::INVALID);
        }

        return [
            'can_approve' => $principal->can(Permission::RefundApprove),
            'threshold_minor' => RefundPolicy::THRESHOLD_MINOR,
            'reasons' => array_map(static fn (RefundReason $r): array => ['code' => $r->value, 'label' => $r->label()], RefundReason::forStaff()),
            'refunds' => array_map(static function (array $row) use ($staffId): array {
                $row['mine'] = $row['requested_by'] === $staffId;
                // PS-2: they may change their answer, never confirm it.
                $row['settle_mine'] = $row['settle_by'] === $staffId;
                unset($row['requested_by'], $row['settle_by']);

                return $row;
            }, $this->refunds->list($filter, self::LIST_LIMIT)),
        ];
    }

    /**
     * @param array<array-key, mixed> $input payment_reference, amount_minor, destination, reason, note, code
     * @throws RefundRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function request(string $staffId, ClientContext $client, array $input): RefundOutcome
    {
        $this->authorizer->authorize($staffId, Permission::RefundIssue, $client);
        $this->stepUp($staffId, $client, $input, self::REQUEST_FIELDS);

        $reference = is_string($input['payment_reference']) ? PaymentReference::tryFrom($input['payment_reference']) : null;
        $amount = $input['amount_minor'];
        $destination = is_string($input['destination']) ? RefundDestination::tryFrom($input['destination']) : null;
        $reason = is_string($input['reason']) ? RefundReason::tryFromStaff($input['reason']) : null;
        $note = $input['note'];
        if ($reference === null || !is_int($amount) || $amount <= 0 || $amount > 10_000_000_000_000 || $destination === null || $reason === null
            || ($note !== null && !is_string($note))) {
            throw $this->refused($staffId, $client, RefundRefused::INVALID);
        }
        $note = $note === null ? null : self::note($note);
        if ($note === false) {
            throw $this->refused($staffId, $client, RefundRefused::INVALID);
        }

        try {
            $outcome = $this->refunds->request(new NewRefund(bin2hex(random_bytes(16)), $reference, $amount, $destination, $reason, $note, $staffId, $this->clock->now()));
        } catch (RefundRefused $e) {
            throw $this->refused($staffId, $client, $e->reason);
        }

        $this->record(AuditEventType::REFUND_REQUESTED, $client, $staffId, $outcome);
        if ($outcome->state !== RefundState::PendingApproval) {
            $this->approved($client, $staffId, $outcome);
        }
        $this->tellStaff($outcome, $outcome->needsApproval ? 'awaiting_approval' : 'requested', $staffId);

        return $outcome;
    }

    /**
     * @param array<array-key, mixed> $input refund_id, code
     * @throws RefundRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function approve(string $staffId, ClientContext $client, array $input): RefundOutcome
    {
        $this->authorizer->authorize($staffId, Permission::RefundApprove, $client);
        $this->stepUp($staffId, $client, $input, self::DECISION_FIELDS);
        $refundId = $this->refundId($staffId, $client, $input['refund_id']);
        try {
            $outcome = $this->refunds->approve($refundId, $staffId, $this->clock->now());
        } catch (RefundRefused $e) {
            throw $this->refused($staffId, $client, $e->reason, $refundId);
        }
        if ($outcome->state === RefundState::Completed) {
            // ER-12: a recorded outside refund, now booked. The gateway already paid the customer; nothing is emailed to them.
            $this->record(AuditEventType::REFUND_APPROVED, $client, $staffId, $outcome);
            $this->record(AuditEventType::REFUND_EXTERNAL_RECORDED, $client, $staffId, $outcome);
            $this->creditNoteIssued($client, $staffId, $outcome);
            $this->tellStaff($outcome, 'recorded_outside', $staffId);

            return $outcome;
        }
        $this->approved($client, $staffId, $outcome);
        $this->tellStaff($outcome, 'approved', $staffId);

        return $outcome;
    }

    /**
     * @param array<array-key, mixed> $input refund_id, code
     * @throws RefundRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function reject(string $staffId, ClientContext $client, array $input): RefundOutcome
    {
        $this->authorizer->authorize($staffId, Permission::RefundApprove, $client);
        $this->stepUp($staffId, $client, $input, self::DECISION_FIELDS);
        $refundId = $this->refundId($staffId, $client, $input['refund_id']);
        try {
            $outcome = $this->refunds->reject($refundId, $staffId, $this->clock->now());
        } catch (RefundRefused $e) {
            throw $this->refused($staffId, $client, $e->reason, $refundId);
        }
        $this->record(AuditEventType::REFUND_REJECTED, $client, $staffId, $outcome);
        $this->tellStaff($outcome, 'rejected', $staffId);

        return $outcome;
    }

    /**
     * Payments ER-11 to ER-13: asks to book a completed outside refund (made in a gateway dashboard) as a refund
     * of ours. Refund rights and a fresh code; it then always waits for a second staff member with approval rights,
     * whose approval books it (never a payout). The customer is not emailed: the gateway already returned their money.
     *
     * @param array<array-key, mixed> $input gateway, gateway_refund_id, reason, note, code
     * @throws RefundRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function recordExternal(string $staffId, ClientContext $client, array $input): RefundOutcome
    {
        $this->authorizer->authorize($staffId, Permission::RefundIssue, $client);
        $this->stepUp($staffId, $client, $input, self::RECORD_FIELDS);

        $gateway = is_string($input['gateway']) ? Gateway::tryFrom($input['gateway']) : null;
        $gatewayRefundId = $input['gateway_refund_id'];
        $reason = is_string($input['reason']) ? RefundReason::tryFromStaff($input['reason']) : null;
        $note = $input['note'];
        if ($gateway === null || !is_string($gatewayRefundId) || preg_match('/^[1-9][0-9]{0,19}$/D', $gatewayRefundId) !== 1 || $reason === null
            || ($note !== null && !is_string($note))) {
            throw $this->refused($staffId, $client, RefundRefused::INVALID);
        }
        $note = $note === null ? null : self::note($note);
        if ($note === false) {
            throw $this->refused($staffId, $client, RefundRefused::INVALID);
        }

        try {
            $outcome = $this->refunds->recordExternal(bin2hex(random_bytes(16)), $gateway, $gatewayRefundId, $reason, $note, $staffId, $this->clock->now());
        } catch (RefundRefused $e) {
            throw $this->refused($staffId, $client, $e->reason);
        }

        $this->audit->record(AuditEventType::REFUND_EXTERNAL_RECORD_REQUESTED, AuditEvent::SUCCESS, $client, accountId: $outcome->accountId, details: [
            'actor' => $staffId,
            'refund' => $outcome->refundId,
            'gateway' => $gateway->value,
            'gateway_refund_id' => $gatewayRefundId,
            'amount_minor' => $outcome->amount->minorUnits,
            'currency' => strtolower($outcome->amount->currency->value),
            'reason' => $outcome->reason->value,
        ]);
        $this->tellStaff($outcome, 'record_requested', $staffId);

        return $outcome;
    }

    /**
     * Withdraws a pending refund. The requester may cancel their own;
     * anyone who may approve may cancel any. No code: nothing is paid.
     *
     * @param array<array-key, mixed> $input refund_id
     * @throws RefundRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function cancel(string $staffId, ClientContext $client, array $input): RefundOutcome
    {
        $principal = $this->authorizer->authorize($staffId, Permission::RefundIssue, $client);
        $this->throttle($staffId);
        if (array_keys($input) !== ['refund_id']) {
            throw $this->refused($staffId, $client, RefundRefused::INVALID);
        }
        $refundId = $this->refundId($staffId, $client, $input['refund_id']);
        try {
            $outcome = $this->refunds->cancel($refundId, $staffId, $principal->can(Permission::RefundApprove), $this->clock->now());
        } catch (RefundRefused $e) {
            throw $this->refused($staffId, $client, $e->reason, $refundId);
        }
        $this->record(AuditEventType::REFUND_CANCELLED, $client, $staffId, $outcome);
        $this->tellStaff($outcome, 'cancelled', $staffId);

        return $outcome;
    }

    /**
     * PY-31: sends a failed gateway refund to the payments worker again.
     * Same amount and credit note; the refund was already decided, so no
     * second approver, but the member's own fresh code.
     *
     * @param array<array-key, mixed> $input refund_id, code
     * @throws RefundRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function retry(string $staffId, ClientContext $client, array $input): RefundOutcome
    {
        $this->authorizer->authorize($staffId, Permission::RefundApprove, $client);
        $this->stepUp($staffId, $client, $input, self::DECISION_FIELDS);
        $refundId = $this->refundId($staffId, $client, $input['refund_id']);
        try {
            $outcome = $this->refunds->retry($refundId, $this->clock->now());
        } catch (RefundRefused $e) {
            throw $this->refused($staffId, $client, $e->reason, $refundId);
        }
        $this->record(AuditEventType::REFUND_RETRIED, $client, $staffId, $outcome);
        $this->tellStaff($outcome, 'retried', $staffId);

        return $outcome;
    }

    /**
     * PS-2: whether a refund the gateway never answered about was paid, as this member saw in the
     * gateway dashboard. It takes effect when two different members give the same answer.
     *
     * @param array<array-key, mixed> $input refund_id, paid and code
     * @throws RefundRefused
     */
    public function settle(string $staffId, ClientContext $client, array $input): RefundOutcome
    {
        $this->authorizer->authorize($staffId, Permission::RefundApprove, $client);
        $this->stepUp($staffId, $client, $input, self::SETTLE_FIELDS);
        $refundId = $this->refundId($staffId, $client, $input['refund_id']);
        $paid = $input['paid'];
        if (!is_bool($paid)) {
            throw $this->refused($staffId, $client, RefundRefused::INVALID, $refundId);
        }
        try {
            $outcome = $this->refunds->settle($refundId, $paid, $staffId, $this->clock->now());
        } catch (RefundRefused $e) {
            throw $this->refused($staffId, $client, $e->reason, $refundId);
        }
        $confirmed = $outcome->state !== RefundState::Submitted;
        $this->audit->record($confirmed ? AuditEventType::REFUND_ANSWER_CONFIRMED : AuditEventType::REFUND_ANSWER_GIVEN, AuditEvent::SUCCESS, $client, accountId: $outcome->accountId, details: [
            'actor' => $staffId,
            'refund' => $outcome->refundId,
            'paid' => $paid,
            'state' => $outcome->state->value,
            'amount_minor' => $outcome->amount->minorUnits,
            'currency' => strtolower($outcome->amount->currency->value),
        ]);
        $this->tellStaff($outcome, ($confirmed ? 'confirmed_' : 'said_') . ($paid ? 'paid' : 'not_paid'), $staffId);

        return $outcome;
    }

    /**
     * @param array<array-key, mixed> $input
     * @param list<string> $fields
     */
    private function stepUp(string $staffId, ClientContext $client, array $input, array $fields): void
    {
        $this->throttle($staffId);
        $retry = $this->limiter->hit('staff:refund_step_up:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        if ($retry > 0) {
            throw new RefundRefused(RefundRefused::THROTTLED, $retry);
        }
        // The shape first, so a malformed request never spends a recovery code.
        $keys = array_keys($input);
        sort($keys);
        if ($keys !== $fields) {
            throw $this->refused($staffId, $client, RefundRefused::INVALID);
        }
        $code = $input['code'];
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, RefundRefused::STEP_UP);
        }
    }

    private function throttle(string $staffId): void
    {
        $retry = $this->limiter->hit('staff:refund_write:' . $staffId, self::WRITES_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new RefundRefused(RefundRefused::THROTTLED, $retry);
        }
    }

    private function refundId(string $staffId, ClientContext $client, mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[a-f0-9]{32}$/D', $value) !== 1) {
            throw $this->refused($staffId, $client, RefundRefused::INVALID);
        }

        return $value;
    }

    /** Plain text, one paragraph or several, at most 500 characters; false when it is not. An empty note is no note. */
    public static function note(string $note): string|false|null
    {
        $note = trim($note);
        if ($note === '') {
            return null;
        }
        if (!mb_check_encoding($note, 'UTF-8') || mb_strlen($note) > self::NOTE_MAX || preg_match('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/', $note) === 1) {
            return false;
        }

        return $note;
    }

    private function approved(ClientContext $client, string $staffId, RefundOutcome $outcome): void
    {
        $this->record(AuditEventType::REFUND_APPROVED, $client, $staffId, $outcome);
        $this->creditNoteIssued($client, $staffId, $outcome);
        $this->tellCustomer($outcome);
    }

    private function creditNoteIssued(ClientContext $client, string $staffId, RefundOutcome $outcome): void
    {
        if ($outcome->creditNoteNumber !== null) {
            $this->audit->record(AuditEventType::CREDIT_NOTE_ISSUED, AuditEvent::SUCCESS, $client, accountId: $outcome->accountId, details: [
                'actor' => $staffId,
                'refund' => $outcome->refundId,
                'credit_note' => strtolower($outcome->creditNoteNumber),
                'invoice_fully_credited' => $outcome->invoiceFullyCredited,
                'order_cancelled' => $outcome->orderCancelled,
            ]);
        }
    }

    private function record(string $type, ClientContext $client, string $staffId, RefundOutcome $outcome): void
    {
        $this->audit->record($type, AuditEvent::SUCCESS, $client, accountId: $outcome->accountId, details: [
            'actor' => $staffId,
            'refund' => $outcome->refundId,
            'state' => $outcome->state->value,
            'amount_minor' => $outcome->amount->minorUnits,
            'currency' => strtolower($outcome->amount->currency->value),
            'destination' => $outcome->destination->value,
            'reason' => $outcome->reason->value,
            'needs_approval' => $outcome->needsApproval,
        ]);
    }

    private function refused(string $staffId, ClientContext $client, string $reason, ?string $refundId = null): RefundRefused
    {
        $details = ['actor' => $staffId, 'reason' => $reason];
        if ($refundId !== null) {
            $details['refund'] = $refundId;
        }
        $this->audit->record(AuditEventType::REFUND_REFUSED, AuditEvent::FAILURE, $client, details: $details);

        return new RefundRefused($reason);
    }

    private function tellCustomer(RefundOutcome $outcome): void
    {
        (new RefundCustomerNotice($this->refunds, $this->outbox, $this->logger))->tell($outcome);
    }

    /** Billing and the staff managers hear about every request and decision (PY-26). Best effort. */
    private function tellStaff(RefundOutcome $outcome, string $event, string $actorId): void
    {
        (new RefundStaffNotices($this->refunds, $this->staff, $this->outbox, $this->logger))->tell($outcome, $event, $actorId);
    }
}
