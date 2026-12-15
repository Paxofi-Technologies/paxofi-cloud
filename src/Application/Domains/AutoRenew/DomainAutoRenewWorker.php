<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\AutoRenew;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\AccountCredit;
use PaxofiCloud\Application\Contracts\BillingStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewal;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewalRefused;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Payments\CreditPayment;
use PaxofiCloud\Domain\Identity\CustomerPermission;
use PaxofiCloud\Domain\Money\Money;

/**
 * The auto-renew run (THREAT-MODEL-PROVISIONING.md PV-237 to PV-242). Runs
 * inside the provisioning worker at most once an hour per process. Each due
 * domain is claimed for the day first, so two workers, or a crash and a
 * restart, never try the same domain and term twice in one UTC day. Orders
 * come from DomainRenewal (same price, lock and checks as a manual renewal);
 * payment comes from AccountCredit (whole total or nothing). It never calls
 * a registrar: the paid order is renewed by the provisioning worker.
 */
final class DomainAutoRenewWorker
{
    public const int INTERVAL_SECONDS = 3600;
    public const int BATCH = 50;
    /** PV-237, DOM-008: try from 30 days before expiry. */
    public const int WITHIN_DAYS = 30;

    private ?\DateTimeImmutable $lastRun = null;

    public function __construct(
        private readonly DomainAutoRenewStore $store,
        private readonly DomainRenewal $renewal,
        private readonly AccountCredit $credit,
        private readonly BillingStore $billing,
        private readonly EmailOutbox $outbox,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        private readonly ?Logger $logger = null,
    ) {
    }

    /** @return int runs finished in this pass (0 when not yet due to run) */
    public function runOnce(): int
    {
        $now = $this->clock->now();
        if ($this->lastRun !== null && $now < $this->lastRun->modify('+' . self::INTERVAL_SECONDS . ' seconds')) {
            return 0;
        }
        $this->lastRun = $now;

        $finished = 0;
        foreach ($this->store->due($now, self::WITHIN_DAYS, self::BATCH) as $domain) {
            $runId = $this->store->claim($domain->domainId, $domain->expiresAt, $now);
            if ($runId === null) {
                continue;
            }
            try {
                [$outcome, $orderId, $email] = $this->attempt($domain, $runId);
            } catch (\Throwable $e) {
                // Ids and the class only; tried again tomorrow.
                $this->logger?->error('domains.auto_renew_failed', ['domain_id' => $domain->domainId, 'error' => $e::class]);
                [$outcome, $orderId, $email] = [AutoRenewOutcome::FAILED, null, null];
            }
            try {
                $this->store->finish($runId, $outcome, $orderId, $this->clock->now(), $email);
                $finished++;
            } catch (\Throwable $e) {
                $this->logger?->error('domains.auto_renew_finish_failed', ['domain_id' => $domain->domainId, 'outcome' => $outcome, 'error' => $e::class]);
            }
        }

        return $finished;
    }

    /** @return array{0: string, 1: ?string, 2: (\Closure(): void)|null} */
    private function attempt(AutoRenewCandidate $domain, string $runId): array
    {
        // PV-238: the identity that turned it on must still be an active member who may make payments.
        if (!$domain->actorActive || !$this->billing->may($domain->actorId, $domain->accountId, CustomerPermission::PaymentsMake)) {
            return [AutoRenewOutcome::CONSENT_LAPSED, null, $this->oncePerTerm($domain, $runId, AutoRenewOutcome::CONSENT_LAPSED)];
        }
        try {
            // PV-238, PV-239: priced now, under the per-domain lock; credit asked before any number is used.
            $placed = $this->renewal->placeAutomatic(
                $domain->actorId,
                $domain->accountId,
                $domain->domainId,
                $domain->termsVersion,
                fn (Money $total): bool => $total->minorUnits > 0 && $total->minorUnits <= $this->credit->available($domain->accountId, $total->currency),
            );
        } catch (DomainRenewalRefused $e) {
            return match ($e->reason) {
                DomainRenewalRefused::INSUFFICIENT_CREDIT => [AutoRenewOutcome::INSUFFICIENT_CREDIT, null, $this->oncePerTerm($domain, $runId, AutoRenewOutcome::INSUFFICIENT_CREDIT)],
                // A manual renewal holds the lock right now: try again tomorrow.
                DomainRenewalRefused::BUSY => [AutoRenewOutcome::FAILED, null, null],
                default => [AutoRenewOutcome::NOT_RENEWABLE, null, null],
            };
        }
        // PV-240: checked again under the account lock; a short balance leaves the order pending payment.
        $paid = $this->credit->payOrder($domain->accountId, $placed['order_id'], $this->clock->now());
        if ($paid === null) {
            return [AutoRenewOutcome::INSUFFICIENT_CREDIT, $placed['order_id'], $this->oncePerTerm($domain, $runId, AutoRenewOutcome::INSUFFICIENT_CREDIT)];
        }
        // PV-244: ids and amounts only.
        $this->audit->record(AuditEventType::PAYMENT_CREDIT_APPLIED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), $domain->actorId, $domain->accountId, [
            'order' => $paid->orderId,
            'invoice' => $paid->invoiceId,
            'amount_minor' => $paid->amount->minorUnits,
            'currency' => strtolower($paid->amount->currency->value),
            'via' => 'auto_renew',
        ]);

        // PV-242: once per order, and an order is paid once.
        return [AutoRenewOutcome::RENEWED, $paid->orderId, $this->email($domain, AutoRenewOutcome::RENEWED, $placed['order_number'], $paid)];
    }

    /**
     * PV-238, PV-241: the owner hears about a stopped auto-renew once per term.
     *
     * @return (\Closure(): void)|null
     */
    private function oncePerTerm(AutoRenewCandidate $domain, string $runId, string $outcome): ?\Closure
    {
        return $this->store->hadOutcome($domain->domainId, $domain->expiresAt, $outcome, $runId) ? null : $this->email($domain, $outcome, null, null);
    }

    /** @return (\Closure(): void)|null null when there is no active owner with a usable address */
    private function email(AutoRenewCandidate $domain, string $outcome, ?string $orderNumber, ?CreditPayment $paid): ?\Closure
    {
        try {
            $to = new EmailAddress((string) $domain->ownerEmail);
        } catch (\InvalidArgumentException) {
            // The domain id only.
            $this->logger?->warning('domains.auto_renew_no_recipient', ['domain_id' => $domain->domainId, 'outcome' => $outcome]);

            return null;
        }
        $parameters = ['name' => $domain->ownerName, 'domain' => $domain->name, 'outcome' => $outcome];
        if ($orderNumber !== null && $paid !== null) {
            $parameters += [
                'order' => $orderNumber,
                'amount_minor' => (string) $paid->amount->minorUnits,
                'currency' => $paid->amount->currency->value,
            ];
        }

        return function () use ($to, $parameters): void {
            $this->outbox->enqueue($to, EmailTemplates::DOMAIN_AUTO_RENEW, $parameters);
        };
    }
}
