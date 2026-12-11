<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DomainCostStore;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\ProvisioningHandler;
use PaxofiCloud\Domain\Pricing\Decimal;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Registers the domain of one paid order line (THREAT-MODEL-PROVISIONING.md
 * §4.1, PV-15 to PV-23). In order: the registrar stored on the line, an
 * uncertain job only looks the domain up (never registers twice), then the
 * period, name servers, registrant and loss guard are checked before the one
 * register call. A success is recorded in `domains`.
 */
final readonly class DomainRegisterHandler implements ProvisioningHandler
{
    /** @var array<string, DomainRegistrar> provider => adapter */
    private array $registrars;

    /**
     * @param list<DomainRegistrar> $registrars
     * @param array<string, string> $costEnvironments provider => cost snapshot environment
     * @param list<string>|null $nameServers from NameServers::fromSetting(); null = invalid setting
     */
    public function __construct(
        private RegistrationStore $store,
        array $registrars,
        private DomainCostStore $costs,
        private array $costEnvironments,
        private FxRateStore $rates,
        private ?array $nameServers,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
        $byProvider = [];
        foreach ($registrars as $registrar) {
            $byProvider[$registrar->provider()] = $registrar;
        }
        $this->registrars = $byProvider;
    }

    public function kind(): JobKind
    {
        return JobKind::DomainRegister;
    }

    public function run(ClaimedJob $job): JobOutcome
    {
        $line = $this->store->line($job->orderId, $job->lineNo);
        if ($line === null || !DomainNames::isValid($line->domain)) {
            return JobOutcome::needsStaff('line_missing');
        }
        $registrar = $this->registrars[$line->registrar] ?? null;
        if ($registrar === null) {
            return JobOutcome::needsStaff('registrar_unsupported');
        }
        if ($job->uncertain) {
            // PV-20: the last attempt may have reached the registrar; look, never buy again.
            return $this->recorded($line, $registrar, $registrar->find($line->domain));
        }
        if ($line->years !== 1) {
            return JobOutcome::needsStaff('period_unsupported');
        }
        if ($this->nameServers === null) {
            return JobOutcome::needsStaff('nameservers_invalid');
        }
        $registrant = Registrant::from($line);
        if ($registrant === null) {
            return JobOutcome::needsStaff('registrant_invalid');
        }
        // PV-28: a member approved this job's price; every other check still ran.
        $hold = $job->lossApproved ? null : $this->lossGuard($line);
        if ($hold !== null) {
            return $hold;
        }

        return $this->recorded($line, $registrar, $registrar->register(new RegistrationRequest($line->domain, $line->years, $registrant, $this->nameServers)));
    }

    /** PV-23: a success is written to `domains` before the job is finished; a crash in between leaves an uncertain job that finds it. */
    private function recorded(RegistrationLine $line, DomainRegistrar $registrar, JobOutcome $outcome): JobOutcome
    {
        if ($outcome->result === JobOutcome::SUCCEEDED) {
            $now = $this->clock->now();
            $this->store->record(new RegisteredDomain(
                bin2hex(random_bytes(16)),
                $line->accountId,
                $line->orderId,
                $line->lineNo,
                $line->domain,
                $line->registrar,
                $outcome->providerRef,
                $registrar->simulated(),
                $now,
                $now->modify('+' . $line->years . ' years'),
            ));
        }

        return $outcome;
    }

    /** PV-19 (DX-7): the registrar's current register cost, in the order currency, must not exceed the price paid before tax. */
    private function lossGuard(RegistrationLine $line): ?JobOutcome
    {
        $tld = DomainNames::extension($line->domain);
        $cost = ($this->costs->latestAccepted($line->registrar, $this->costEnvironments[$line->registrar] ?? 'live') ?? [])[$tld] ?? null;
        $rates = $this->rates->latestAccepted();
        if ($cost === null || $rates === null) {
            $this->hold($line, $tld, null);

            return JobOutcome::needsStaff('cost_unknown');
        }
        try {
            $converted = Decimal::ceilToInt($rates->rates->convert($cost->register->minor, $cost->register->currency, $line->currency));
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

    private function hold(RegistrationLine $line, string $tld, ?int $costMinor): void
    {
        $details = [
            'order_id' => $line->orderId,
            'line_no' => $line->lineNo,
            'registrar' => $line->registrar,
            'extension' => $tld,
            'currency' => strtolower($line->currency->value),
            'price_minor' => $line->priceMinor,
        ];
        // No cost means no cost price or no rates: the reason is the absence of cost_minor.
        if ($costMinor !== null) {
            $details['cost_minor'] = $costMinor;
        }
        $this->audit->record(AuditEventType::PROVISIONING_LOSS_HOLD, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $line->accountId, details: $details);
    }
}
