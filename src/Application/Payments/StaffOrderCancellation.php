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
use PaxofiCloud\Application\Contracts\InvoiceExpiryStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Payments\OrderCancelReason;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Staff cancel a customer's unpaid order (THREAT-MODEL-PAYMENTS.md §14, SC-1 to SC-3, PT-73 to PT-76).
 * The rules and the transaction are the customer's own (PY-16): only an unpaid invoice, never while a
 * payment attempt is open. On top: `billing.refund.issue`, the member's own fresh code, a fixed reason,
 * an audit record with the actor, and an email to the account owner that never states the reason.
 */
final readonly class StaffOrderCancellation
{
    public const int CANCELS_PER_HOUR = 20;
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    private const array FIELDS = ['code', 'order_id', 'reason'];

    /** @param \Closure(string, string, ClientContext): bool $verifyCode */
    public function __construct(
        private StaffAuthorizer $authorizer,
        private InvoiceExpiryStore $orders,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private Clock $clock,
        private AuditTrail $audit,
        private EmailOutbox $outbox,
        private Logger $logger,
    ) {
    }

    /** @return list<array{code: string, label: string}> */
    public static function reasons(): array
    {
        return array_map(static fn (OrderCancelReason $r): array => ['code' => $r->value, 'label' => $r->label()], OrderCancelReason::cases());
    }

    /**
     * @param array<array-key, mixed> $input order_id, reason, code
     * @throws StaffCancelRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function cancel(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::RefundIssue, $client);
        $retry = $this->limiter->hit('staff:order_cancel:' . $staffId, self::CANCELS_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new StaffCancelRefused(StaffCancelRefused::THROTTLED, $retry);
        }
        $retry = $this->limiter->hit('staff:order_cancel_step_up:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        if ($retry > 0) {
            throw new StaffCancelRefused(StaffCancelRefused::THROTTLED, $retry);
        }
        // The shape first, so a malformed request never spends a recovery code.
        $keys = array_keys($input);
        sort($keys);
        $orderId = $input['order_id'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? OrderCancelReason::tryFrom($input['reason']) : null;
        if ($keys !== self::FIELDS || !is_string($orderId) || preg_match('/^[a-f0-9]{32}$/D', $orderId) !== 1 || $reason === null) {
            throw $this->refused($staffId, $client, StaffCancelRefused::INVALID, null);
        }
        $code = $input['code'];
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, StaffCancelRefused::STEP_UP, $orderId);
        }

        $context = $this->orders->cancelContext($orderId);
        if ($context === null) {
            throw $this->refused($staffId, $client, StaffCancelRefused::NOT_FOUND, $orderId);
        }
        $result = $this->orders->cancel($context['account_id'], $orderId, $this->clock->now());
        if ($result !== 'cancelled') {
            throw $this->refused($staffId, $client, match ($result) {
                'payment_in_progress' => StaffCancelRefused::PAYMENT_IN_PROGRESS,
                'not_found' => StaffCancelRefused::NOT_FOUND,
                default => StaffCancelRefused::NOT_CANCELLABLE,
            }, $orderId, $context['account_id']);
        }

        $this->audit->record(AuditEventType::ORDER_CANCELLED, AuditEvent::SUCCESS, $client, accountId: $context['account_id'], details: [
            'actor' => $staffId,
            'order' => $orderId,
            'reason' => $reason->value,
        ]);
        $this->tellCustomer($orderId, $context);
    }

    private function refused(string $staffId, ClientContext $client, string $reason, ?string $orderId, ?string $accountId = null): StaffCancelRefused
    {
        $details = ['actor' => $staffId, 'reason' => $reason];
        if ($orderId !== null) {
            $details['order'] = $orderId;
        }
        $this->audit->record(AuditEventType::ORDER_CANCEL_REFUSED, AuditEvent::FAILURE, $client, accountId: $accountId, details: $details);

        return new StaffCancelRefused($reason);
    }

    /**
     * SC-3: best effort; the cancel and its audit record stand either way.
     *
     * @param array{account_id: string, order_number: string, invoice_number: string, owner_email: ?string, owner_name: string} $context
     */
    private function tellCustomer(string $orderId, array $context): void
    {
        if ($context['owner_email'] === null) {
            $this->logger->warning('orders.staff_cancel_no_owner', ['order' => $orderId]);

            return;
        }
        try {
            $this->outbox->enqueue(new EmailAddress($context['owner_email']), EmailTemplates::ORDER_CANCELLED_BY_STAFF, [
                'name' => $context['owner_name'],
                'order' => $context['order_number'],
                'invoice' => $context['invoice_number'],
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('orders.staff_cancel_email_failed', ['order' => $orderId, 'error' => $e::class]);
        }
    }
}
