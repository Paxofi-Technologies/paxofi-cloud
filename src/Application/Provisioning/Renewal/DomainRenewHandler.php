<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Renewal;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DomainCostStore;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\ProvisioningHandler;
use PaxofiCloud\Application\Provisioning\Registration\DomainNames;
use PaxofiCloud\Domain\Domains\RenewalWindow;
use PaxofiCloud\Domain\Pricing\Decimal;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Renews the domain of one paid renewal line (THREAT-MODEL-PROVISIONING.md
 * §4.18, PV-144 to PV-146). In order: the line and its domain must agree
 * (same account, name and registrar); a renewal already recorded succeeds at
 * once; an uncertain job only asks whether the renewal happened (never renews
 * twice); then the period, the 10-year limit and the loss guard on the
 * registrar's renew cost; then the one renew call. A success is recorded in
 * `domain_renewals` before the job finishes.
 */
final readonly class DomainRenewHandler implements ProvisioningHandler
{
    /** @var array<string, DomainRenewer> provider => adapter */
    private array $renewers;

    /**
     * @param list<DomainRenewer> $renewers
     * @param array<string, string> $costEnvironments provider => cost snapshot environment
     */
    public function __construct(
        private RenewalStore $store,
        array $renewers,
        private DomainCostStore $costs,
        private array $costEnvironments,
        private FxRateStore $rates,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
        $byProvider = [];
        foreach ($renewers as $renewer) {
            $byProvider[$renewer->provider()] = $renewer;
        }
        $this->renewers = $byProvider;
    }

    public function kind(): JobKind
    {
        return JobKind::DomainRenew;
    }

    public function run(ClaimedJob $job): JobOutcome
    {
        $line = $this->store->line($job->orderId, $job->lineNo);
        if ($line === null || !DomainNames::isValid($line->domainName) || $line->domainAccountId !== $line->accountId
            || $line->lineDomain !== $line->domainName || $line->lineRegistrar !== $line->domainRegistrar) {
            return JobOutcome::needsStaff('line_missing');
        }
        if ($line->recorded) {
            // PV-146: a crash after the record and before the outcome.
            return JobOutcome::succeeded();
        }
        $renewer = $this->renewers[$line->domainRegistrar] ?? null;
        if ($renewer === null) {
            return JobOutcome::needsStaff('registrar_unsupported');
        }
        if ($renewer->simulated() !== $line->simulated) {
            // A simulated domain is never renewed for real, nor a real one by the simulator.
            return JobOutcome::needsStaff('simulated_mismatch');
        }
        $request = new RenewalRequest($line->domainName, $line->years, $line->expiresBefore);
        if ($job->uncertain) {
            // PV-145: the last attempt may have reached the registrar; ask, never renew again.
            return $this->recorded($line, $renewer, $request, $renewer->confirm($request));
        }
        if ($line->years !== 1) {
            return JobOutcome::needsStaff('period_unsupported');
        }
        if (!RenewalWindow::withinTermLimit($request->newExpiry(), $this->clock->now())) {
            // Nothing was sent, so the line is refunded (PV-144, section 4.3).
            return JobOutcome::failed('renewal_term_limit');
        }
        // PV-28: a member approved this job's price; every other check still ran.
        $hold = $job->lossApproved ? null : $this->lossGuard($line);
        if ($hold !== null) {
            return $hold;
        }

        return $this->recorded($line, $renewer, $request, $renewer->renew($request));
    }

    private function recorded(RenewalLine $line, DomainRenewer $renewer, RenewalRequest $request, JobOutcome $outcome): JobOutcome
    {
        if ($outcome->result === JobOutcome::SUCCEEDED) {
            $this->store->record(new RenewedDomain(
                bin2hex(random_bytes(16)),
                $line->domainId,
                $line->orderId,
                $line->lineNo,
                $line->years,
                $line->expiresBefore,
                $request->newExpiry(),
                $renewer->simulated(),
                $this->clock->now(),
            ));
        }

        return $outcome;
    }

    /** PV-144 (PV-19, DX-7): the registrar's current renew cost, in the order currency, must not exceed the price paid before tax. */
    private function lossGuard(RenewalLine $line): ?JobOutcome
    {
        $tld = DomainNames::extension($line->domainName);
        $cost = ($this->costs->latestAccepted($line->domainRegistrar, $this->costEnvironments[$line->domainRegistrar] ?? 'live') ?? [])[$tld] ?? null;
        $rates = $this->rates->latestAccepted();
        if ($cost === null || $rates === null) {
            $this->hold($line, $tld, null);

            return JobOutcome::needsStaff('cost_unknown');
        }
        try {
            $converted = Decimal::ceilToInt($rates->rates->convert($cost->renew->minor, $cost->renew->currency, $line->currency));
        } catch (\Throwable) {
            $this->hold($line, $tld, null);

            return JobOutcome::needsStaff('cost_unknown');
        }
        if ($converted > $line->priceMinor) {
            $this->hold($line, $tld, $converted);

            return JobOutcome::needsStaff('loss_hold');
        }

        return null;
    }

    private function hold(RenewalLine $line, string $tld, ?int $costMinor): void
    {
        $details = [
            'order_id' => $line->orderId,
            'line_no' => $line->lineNo,
            'registrar' => $line->domainRegistrar,
            'extension' => $tld,
            'currency' => strtolower($line->currency->value),
            'price_minor' => $line->priceMinor,
        ];
        if ($costMinor !== null) {
            $details['cost_minor'] = $costMinor;
        }
        $this->audit->record(AuditEventType::PROVISIONING_LOSS_HOLD, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $line->accountId, details: $details);
    }
}
