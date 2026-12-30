<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Application\Contracts\DomainCostStore;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Domains\Dns\Cleanup\LeftoverZones;
use PaxofiCloud\Application\Domains\Dns\OurNameServers;
use PaxofiCloud\Application\Domains\RoutedAvailabilityChecker;
use PaxofiCloud\Application\Operations\Switches\OrderLevel;
use PaxofiCloud\Application\Operations\Switches\OrderLevels;
use PaxofiCloud\Application\Operations\Switches\SwitchedRegistrars;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\ProvisioningHandler;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Pricing\Decimal;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PaxofiCloud\Domain\Registrar\CostAmount;

/**
 * Registers the domain of one paid order line (THREAT-MODEL-PROVISIONING.md
 * §4.1, PV-15 to PV-23). In order: the registrar stored on the line, an
 * uncertain job only looks the domain up (never registers twice), then the
 * period, name servers, registrant and loss guard are checked, and the
 * registrar is asked about the name once more (§4.10, PV-71 to PV-75), before
 * the one register call. A success is recorded in `domains`.
 *
 * When the default name servers include ours, the zone is created on our DNS
 * servers before the register call (ADR-003 rule 7, domain management DM-16),
 * so the domain resolves from its first minute. Without the zone nothing is
 * bought. When the registrar then refuses the name, its zone is removed,
 * unless a domain of that name is held with us, whose zone it would be.
 *
 * Section 4.37: before the loss guard, a job that is not uncertain moves to
 * the next registrar when its own is down (RegistrarFailover). Section 4.45:
 * the name is then checked by the registrar it moved to.
 */
final readonly class DomainRegisterHandler implements ProvisioningHandler
{
    /** OS-17: held because staff paused new orders at the registrar. */
    public const string PAUSED = 'registrar_paused';

    /** @var array<string, DomainRegistrar> provider => adapter */
    private array $registrars;
    /** @var array<'simulated'|'real', DnsZones> */
    private array $zones;

    /**
     * @param list<DomainRegistrar> $registrars
     * @param array<string, string> $costEnvironments provider => cost snapshot environment
     * @param list<string>|null $nameServers from NameServers::fromSetting(); null = invalid setting
     * @param OrderLevels $levels OS-14: the "New domain orders" setting of each registrar
     * @param list<DnsZones> $zones our DNS servers: the simulator for simulated registrars, PowerDNS for real ones
     * @param ProviderCircuit|null $checkCircuit PV-288: the registrar breakers, which also guard the check before registration
     * @param (\Closure(int, int): int)|null $random inclusive random integer, for tests
     * @param RegistrarFailover|null $failover section 4.37: moves the line when its registrar is down
     * @param array<string, AvailabilityChecker> $ownChecks PV-378: registrar => its own name check, beside the default one
     * @param LeftoverZones|null $leftovers PV-400: removes the zone an earlier holder of the name left behind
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
        private ?AvailabilityChecker $availability,
        private OrderLevels $levels,
        array $zones = [],
        private ?ProviderCircuit $checkCircuit = null,
        private ?\Closure $random = null,
        private ?RegistrarFailover $failover = null,
        private array $ownChecks = [],
        private ?LeftoverZones $leftovers = null,
    ) {
        $byProvider = [];
        foreach ($registrars as $registrar) {
            $byProvider[$registrar->provider()] = $registrar;
        }
        $this->registrars = $byProvider;
        $byKind = [];
        foreach ($zones as $zone) {
            $byKind[$zone->simulated() ? 'simulated' : 'real'] = $zone;
        }
        $this->zones = $byKind;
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
        // OS-17: a paused registrar's paid orders wait where they are: not moved, checked or bought.
        if ($this->levels->level($line->registrar, DomainNames::extension($line->domain)) === OrderLevel::Paused) {
            return JobOutcome::deferred(self::PAUSED, SwitchedRegistrars::WAIT_SECONDS);
        }
        // PV-312 to PV-318: a job that cannot have reached its registrar leaves it while it is down.
        $moved = $this->failover?->moveIfDown($line, $this->registrars, fn (string $registrar): ?CircuitState => $this->nameCheckState($line->domain, $registrar));
        if ($moved !== null) {
            $line = $moved;
            $registrar = $this->registrars[$line->registrar] ?? null;
            if ($registrar === null) {
                return JobOutcome::needsStaff('registrar_unsupported');
            }
        }
        // PV-28: a member approved this job's price; every other check still ran. PV-316: an approval was for the
        // registrar the line has left, so a moved line always passes the guard at its new one.
        $hold = $job->lossApproved && $moved === null ? null : $this->lossGuard($line);
        if ($hold !== null) {
            return $hold;
        }
        // PV-71: a price approval skips only the loss guard; the name is always asked about again.
        $refusal = $this->stillAvailable($line);
        if ($refusal !== null) {
            return $refusal;
        }

        $zones = null;
        if (OurNameServers::anyIn($this->nameServers)) {
            $zones = $this->zones[$registrar->simulated() ? 'simulated' : 'real'] ?? null;
            $notReady = $this->zoneReady($line, $zones);
            if ($notReady !== null) {
                return $notReady;
            }
        }
        $outcome = $registrar->register(new RegistrationRequest($line->domain, $line->years, $registrant, $this->nameServers, $line->privacy));
        if ($zones !== null && $outcome->result === JobOutcome::FAILED) {
            $this->removeZone($line, $zones);
        }

        return $this->recorded($line, $registrar, $outcome, true);
    }

    /** DM-16: null once the zone is on our DNS servers; otherwise why nothing may be bought yet. */
    private function zoneReady(RegistrationLine $line, ?DnsZones $zones): ?JobOutcome
    {
        if ($zones === null) {
            return JobOutcome::needsStaff('dns_unavailable');
        }
        $zone = $this->leftovers?->beforeRegistration($zones, $line->domain) ?? $zones->createZone($line->domain);
        if ($zone->result === JobOutcome::SUCCEEDED) {
            return null;
        }
        $this->audit->record(AuditEventType::DOMAIN_DNS_ZONE_NOT_CREATED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $line->accountId, details: [
            'order_id' => $line->orderId,
            'line_no' => $line->lineNo,
            'provider' => $zones->provider(),
            'code' => $zone->code ?? $zone->result,
        ]);

        // Nothing was sent to the registrar, so a short DNS problem is simply tried again.
        return $zone->result === JobOutcome::RETRY || $zone->result === JobOutcome::DEFERRED
            ? JobOutcome::retry('dns_zone_pending')
            : JobOutcome::needsStaff($zone->code === 'dns_zone_in_use' ? $zone->code : 'dns_zone_failed');
    }

    /** DM-16: a zone only for a domain we hold. The registrar refused the name, so its new zone goes. */
    private function removeZone(RegistrationLine $line, DnsZones $zones): void
    {
        // createZone() succeeds when the zone exists, so it may belong to a domain already held with us: never remove that one.
        if ($this->store->nameHeld($line->domain)) {
            return;
        }
        $removed = $zones->deleteZone($line->domain);
        if ($removed->result !== JobOutcome::SUCCEEDED) {
            $this->audit->record(AuditEventType::DOMAIN_DNS_ZONE_LEFT, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $line->accountId, details: [
                'order_id' => $line->orderId,
                'line_no' => $line->lineNo,
                'provider' => $zones->provider(),
                'code' => $removed->code ?? $removed->result,
            ]);
        }
    }

    /**
     * PV-23: a success is written to `domains` before the job is finished; a crash in between leaves an uncertain job that finds it.
     * PV-396: only a register call that itself succeeded is known to have set the name servers. A domain found by a
     * lookup, as every Spaceship one is, gets them right after; setting the same list twice is harmless.
     */
    private function recorded(RegistrationLine $line, DomainRegistrar $registrar, JobOutcome $outcome, bool $registeredNow = false): JobOutcome
    {
        if ($outcome->result === JobOutcome::SUCCEEDED) {
            $ours = $this->nameServers !== null && OurNameServers::anyIn($this->nameServers) ? $this->nameServers : null;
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
                $ours,
                $registeredNow,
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

    /** PV-72 to PV-75, PV-378: null only for an available, non-premium answer for this name. */
    private function stillAvailable(RegistrationLine $line): ?JobOutcome
    {
        $checks = $this->checksFor($line->domain, $line->registrar, $this->hasMoved($line));
        if ($checks === []) {
            return JobOutcome::needsStaff('availability_unchecked');
        }
        $circuit = $this->checkCircuit();
        $undecided = null;
        $shortest = null;
        foreach ($checks as $checkedBy => $check) {
            // PV-288, PV-289: a check waits behind the breakers of the registrar that answers it.
            $wait = $circuit?->wait($checkedBy) ?? 0;
            if ($wait > 0) {
                $shortest = min($shortest ?? $wait, $wait);
                continue;
            }
            $answer = $this->ask($check, $checkedBy, $line->domain, $circuit);
            if ($answer instanceof JobOutcome) {
                $undecided ??= $answer;
                continue;
            }
            if ($answer->premium) {
                $this->premiumHold($line, $answer->premiumCost);

                return JobOutcome::needsStaff('premium_name');
            }
            // PV-74: nothing was sent for this job, so a taken name is refunded; never looked up in our account.
            if ($answer->status !== 'unknown') {
                return match ($answer->status) {
                    'available' => null,
                    'taken' => JobOutcome::failed('domain_taken'),
                    default => JobOutcome::failed('domain_unavailable'),
                };
            }
            $undecided ??= JobOutcome::retry('availability_unknown');
        }
        if ($undecided !== null) {
            return $undecided;
        }
        $spread = ($this->random ?? static fn (int $min, int $max): int => random_int($min, $max))(0, CircuitBreakingRegistrar::MAX_SPREAD_SECONDS);

        return JobOutcome::deferred(CircuitBreakingRegistrar::CODE, ($shortest ?? 0) + $spread);
    }

    /** One check's answer for the name, or the outcome when it gave none (PV-75, PV-290). */
    private function ask(AvailabilityChecker $check, string $checkedBy, string $domain, ?ProviderCircuit $circuit): AvailabilityAnswer|JobOutcome
    {
        try {
            $answer = $check->checkAvailability([$domain])[$domain] ?? null;
        } catch (RegistrarUnavailable $e) {
            // PV-290: an outage counts against the breaker; a credential problem does not.
            $failure = match ($e->reason) {
                'transport' => 'transport',
                'provider_error' => 'registrar_error',
                'rate_limited' => 'rate_limited',
                'malformed' => 'reply_unreadable',
                default => null,
            };
            if ($failure !== null) {
                $circuit?->record($checkedBy, JobOutcome::retry($failure));
            }

            return match (true) {
                $e->reason === 'credential_missing' => JobOutcome::needsStaff('credential_missing'),
                $e->needsNewCredential() => JobOutcome::needsStaff('registrar_unauthorised'),
                default => JobOutcome::retry('availability_unknown'),
            };
        } catch (\InvalidArgumentException) {
            return JobOutcome::retry('availability_unknown');
        }
        // PV-290: the registrar answered, whatever it said about the name.
        $circuit?->record($checkedBy, JobOutcome::succeeded());

        return $answer ?? JobOutcome::needsStaff('availability_unchecked');
    }

    /**
     * PV-378: the checks that can answer this name for a registrar, in the order they are asked.
     *
     * @return array<string, AvailabilityChecker> the registrar that answers => its check
     */
    private function checksFor(string $domain, string $registrar, bool $moved): array
    {
        $default = $this->availability === null ? [] : [RoutedAvailabilityChecker::checkedBy($domain) => $this->availability];
        $own = isset($this->ownChecks[$registrar]) ? [$registrar => $this->ownChecks[$registrar]] : [];

        return $moved ? $own + $default : $default + $own;
    }

    /** PV-376, PV-377: the best breaker state among a registrar's checks, or null when none is connected. */
    private function nameCheckState(string $domain, string $registrar): ?CircuitState
    {
        $best = null;
        foreach (array_keys($this->checksFor($domain, $registrar, false)) as $checkedBy) {
            $state = $this->checkCircuit()?->state($checkedBy) ?? CircuitState::Closed;
            $best = $best?->better($state) ?? $state;
        }

        return $best;
    }

    private function checkCircuit(): ?ProviderCircuit
    {
        return $this->checkCircuit === null ? null : new OperationCircuit($this->checkCircuit, OperationCircuit::CHECK);
    }

    private function hasMoved(RegistrationLine $line): bool
    {
        return isset($this->ownChecks[$line->registrar]) && $this->store->failedOverFrom($line->orderId, $line->lineNo) !== [];
    }

    private function premiumHold(RegistrationLine $line, ?CostAmount $cost): void
    {
        $details = [
            'order_id' => $line->orderId,
            'line_no' => $line->lineNo,
            'registrar' => $line->registrar,
            'extension' => DomainNames::extension($line->domain),
        ];
        if ($cost !== null) {
            $details['premium_currency'] = strtolower($cost->currency->value);
            $details['premium_minor'] = $cost->minor;
        }
        $this->audit->record(AuditEventType::PROVISIONING_PREMIUM_HOLD, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $line->accountId, details: $details);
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
