<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\AccountCredit;
use PaxofiCloud\Application\Contracts\BillingStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\HostingCreditRenewalStore;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewOutcome;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Identity\CustomerPermission;

/**
 * Pays hosting renewal invoices from account credit where the customer asked
 * for it (THREAT-MODEL-HOSTING.md HO-46), by the rules of domain auto-renew
 * (PV-237 to PV-242): claimed once a day, the whole invoice or nothing. It
 * makes no invoice and never contacts a hosting server.
 *
 * Not readonly: it remembers when it last ran.
 */
final class HostingCreditRenewalRun
{
    public const int INTERVAL_SECONDS = 900;
    private const int BATCH = 50;

    private ?\DateTimeImmutable $lastRun = null;

    public function __construct(
        private readonly HostingCreditRenewalStore $store,
        private readonly AccountCredit $credit,
        private readonly BillingStore $billing,
        private readonly EmailOutbox $outbox,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        private readonly ?Logger $logger = null,
    ) {
    }

    /** @return int tries finished in this pass */
    public function runOnce(): int
    {
        $now = $this->clock->now();
        if ($this->lastRun !== null && $now < $this->lastRun->modify('+' . self::INTERVAL_SECONDS . ' seconds')) {
            return 0;
        }
        $this->lastRun = $now;
        $finished = 0;
        foreach ($this->store->due($now, self::BATCH) as $candidate) {
            $runId = $this->store->claim($candidate, $now);
            if ($runId === null) {
                continue;
            }
            try {
                $outcome = $this->attempt($candidate, $now);
            } catch (\Throwable $e) {
                // Tried again tomorrow.
                $this->logger?->error('hosting.credit_renewal_failed', ['service' => $candidate->serviceId, 'error' => $e::class]);
                $outcome = AutoRenewOutcome::FAILED;
            }
            // An invoice is paid once; the other two are told once per paid period.
            $tell = $outcome === AutoRenewOutcome::RENEWED
                || ($outcome !== AutoRenewOutcome::FAILED && !$this->store->hadOutcome($candidate->serviceId, $candidate->termEnd, $outcome, $runId));
            try {
                $this->store->finish($runId, $outcome, $now, $tell ? $this->email($candidate, $outcome) : null);
                $finished++;
            } catch (\Throwable $e) {
                $this->logger?->error('hosting.credit_renewal_finish_failed', ['service' => $candidate->serviceId, 'outcome' => $outcome, 'error' => $e::class]);
            }
        }

        return $finished;
    }

    private function attempt(HostingCreditCandidate $c, \DateTimeImmutable $now): string
    {
        if (!$c->actorActive || !$this->billing->may($c->actorId, $c->accountId, CustomerPermission::PaymentsMake)) {
            return AutoRenewOutcome::CONSENT_LAPSED;
        }
        if ($c->total->minorUnits > $this->credit->available($c->accountId, $c->total->currency)) {
            return AutoRenewOutcome::INSUFFICIENT_CREDIT;
        }
        // Checked again under the account's lock. Null here: paid, cancelled or spent a moment ago.
        $paid = $this->credit->payOrder($c->accountId, $c->orderId, $now);
        if ($paid === null) {
            return AutoRenewOutcome::FAILED;
        }
        $this->audit->record(AuditEventType::PAYMENT_CREDIT_APPLIED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), $c->actorId, $c->accountId, [
            'order' => $paid->orderId,
            'invoice' => $paid->invoiceId,
            'amount_minor' => $paid->amount->minorUnits,
            'currency' => strtolower($paid->amount->currency->value),
            'via' => 'hosting_renewal',
        ]);

        return AutoRenewOutcome::RENEWED;
    }

    /** @return (\Closure(): void)|null null when there is no owner to write to */
    private function email(HostingCreditCandidate $c, string $outcome): ?\Closure
    {
        try {
            $to = new EmailAddress((string) $c->ownerEmail);
        } catch (\InvalidArgumentException) {
            $this->logger?->warning('hosting.credit_renewal_no_recipient', ['service' => $c->serviceId, 'outcome' => $outcome]);

            return null;
        }

        return function () use ($to, $c, $outcome): void {
            $this->outbox->enqueue($to, EmailTemplates::HOSTING_CREDIT_RENEWAL, [
                'name' => $c->ownerName,
                'outcome' => $outcome,
                'domain' => $c->domain,
                'plan' => $c->planName,
                'invoice' => $c->invoiceNumber,
                'total_minor' => (string) $c->total->minorUnits,
                'currency' => $c->total->currency->value,
            ]);
        };
    }
}
