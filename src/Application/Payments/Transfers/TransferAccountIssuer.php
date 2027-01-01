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
use PaxofiCloud\Application\Payments\GatewayUnavailable;

/**
 * Payments worker step (THREAT-MODEL-PAYMENTS.md BT-4): asks Paystack for the
 * account number of one requested transfer account at a time. Only this
 * process holds the key (PY-3). A gateway that cannot answer is tried again
 * five minutes later, at most MAX_TRIES times; a refusal, a missing
 * permission or a wrong key ends the request as failed, and the customer can
 * ask again. It is not behind the switch: a request made while it was on is
 * finished (BT-13).
 */
final readonly class TransferAccountIssuer
{
    public const int MAX_TRIES = 5;
    public const int MAX_PER_RUN = 5;

    public function __construct(
        private BankTransferStore $transfers,
        private BankTransferGateway $gateway,
        private AuditTrail $audit,
        private Clock $clock,
        private Logger $logger,
    ) {
    }

    /** @return int requests handled */
    public function runOnce(): int
    {
        $handled = 0;
        while ($handled < self::MAX_PER_RUN && ($claimed = $this->transfers->claimRequested($this->clock->now())) !== null) {
            $handled++;
            $this->issue($claimed);
        }

        return $handled;
    }

    private function issue(TransferAccountToIssue $claimed): void
    {
        if ($claimed->request === null) {
            $this->fail($claimed, $claimed->refusal ?? 'not_allowed');

            return;
        }
        try {
            $issued = $this->gateway->openAccount($claimed->request);
        } catch (GatewayUnavailable $e) {
            $this->logger->warning('payments.transfer_account_unavailable', ['transfer_account' => $claimed->id, 'reason' => $e->reason]);
            if ($e->needsNewCredential() || $e->reason === 'rejected' || $claimed->tries + 1 >= self::MAX_TRIES) {
                $this->fail($claimed, $e->reason);
            } else {
                $this->transfers->triedLater($claimed->id, $this->clock->now());
            }

            return;
        } catch (\Throwable $e) {
            // Never the message: it may quote a gateway body (PY-19).
            $this->logger->error('payments.transfer_account_error', ['transfer_account' => $claimed->id, 'error' => $e::class]);
            $this->transfers->triedLater($claimed->id, $this->clock->now());

            return;
        }
        if ($this->transfers->issued($claimed->id, $issued, $this->clock->now())) {
            $this->audit->record(AuditEventType::PAYMENT_TRANSFER_ACCOUNT_ISSUED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $claimed->accountId, details: [
                'transfer_account' => $claimed->id,
                'gateway' => 'paystack',
            ]);
        }
    }

    private function fail(TransferAccountToIssue $claimed, string $reason): void
    {
        if ($this->transfers->failed($claimed->id, $reason, $this->clock->now())) {
            $this->audit->record(AuditEventType::PAYMENT_TRANSFER_ACCOUNT_FAILED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $claimed->accountId, details: [
                'transfer_account' => $claimed->id,
                'gateway' => 'paystack',
                'reason' => $reason,
            ]);
        }
    }
}
