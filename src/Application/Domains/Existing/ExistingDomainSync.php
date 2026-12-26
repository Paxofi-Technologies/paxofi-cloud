<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ProviderCircuit;

/**
 * Reads the domains in our registrar accounts, in the provider worker
 * (THREAT-MODEL-EXISTING-DOMAINS.md ED-1 to ED-6). Each call does a little:
 * one registrar's list, or a few owners' details a second apart. It never
 * reports to the registrar's breaker, so it can never pause orders, and it
 * changes nothing at the registrar.
 */
final class ExistingDomainSync
{
    public const int OWNERS_PER_RUN = 5;
    public const int GONE_AFTER_HOURS = 12;
    private const int PAUSE_MINUTES = 10;

    /** @var array<string, RegistrarDomainLister> */
    private readonly array $listers;
    /** @var array<string, \DateTimeImmutable> registrar => not asked again before */
    private array $paused = [];
    private bool $rehashed = false;

    /**
     * @param list<RegistrarDomainLister> $listers
     * @param \Closure(int): void $sleep milliseconds
     * @param list<ExistingDomainWork> $first what people wait for, in order, before the daily reads
     */
    public function __construct(
        private readonly ExistingDomainStore $store,
        array $listers,
        private readonly ProviderCircuit $circuit,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        private readonly \Closure $sleep,
        string $appEnv,
        private readonly ?Logger $logger = null,
        private readonly array $first = [],
        private readonly ?OwnerEmailHash $hash = null,
    ) {
        $byProvider = [];
        foreach ($listers as $lister) {
            // ED-5: customers' details never reach a test site, and production never shows made-up domains.
            if ($lister->simulated() === ($appEnv === 'production')) {
                throw new \LogicException('Real registrar lists are read in production only, simulated ones never there.');
            }
            $byProvider[$lister->provider()] = $lister;
        }
        $this->listers = $byProvider;
    }

    /** @return int lists, owners and single domains read */
    public function runOnce(): int
    {
        // Staff are waiting for these, so they go before the daily reads.
        foreach ($this->first as $work) {
            if ($work->runOnce() > 0) {
                return 1;
            }
        }
        $now = $this->clock->now();
        if ($this->hash !== null && !$this->rehashed) {
            // Owners read before there was a hash, or with an older key: read again now, not within the week.
            $this->store->ownersWithoutKey(array_keys($this->listers), $this->hash->keyId, $now);
            $this->rehashed = true;
        }
        $open = array_filter(
            $this->listers,
            fn (string $registrar): bool => $this->circuit->wait($registrar) === 0,
            ARRAY_FILTER_USE_KEY,
        );
        foreach ($open as $registrar => $lister) {
            $sync = $this->store->sync($registrar);
            if ($sync->isDue($now)) {
                $this->list($lister, $sync, $now);

                return 1;
            }
        }
        $ready = array_values(array_filter(array_keys($open), fn (string $r): bool => ($this->paused[$r] ?? $now) <= $now));

        return $ready === [] ? 0 : $this->owners($ready, $now);
    }

    private function list(RegistrarDomainLister $lister, DomainListSync $sync, \DateTimeImmutable $now): void
    {
        $registrar = $lister->provider();
        try {
            $list = $lister->listDomains();
        } catch (RegistrarListFailed $e) {
            $this->store->saveFailure($sync, $e->reason, $now);
            // Hourly tries of a registrar that stays down are one event, not many.
            if ($sync->lastCode !== $e->reason || $sync->requestedAt !== null) {
                $this->record(AuditEvent::FAILURE, ['registrar' => $registrar, 'reason' => $e->reason]);
            }

            return;
        }
        unset($this->paused[$registrar]);
        $saved = $this->store->saveList($sync, $list, $now->modify('-' . self::GONE_AFTER_HOURS . ' hours'), $now);
        $this->record(AuditEvent::SUCCESS, ['registrar' => $registrar, 'found' => count($list->domains), 'unreadable' => $list->unreadable, 'gone' => $saved['gone']]);
        foreach ($saved['renewals'] as $changed) {
            $this->audit->record(AuditEventType::REGISTRAR_RENEWAL_CHANGED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), details: ['entry' => $changed['id'], 'registrar' => $registrar, 'state' => $changed['state']]);
        }
    }

    /** @param list<string> $registrars */
    private function owners(array $registrars, \DateTimeImmutable $now): int
    {
        $read = 0;
        foreach ($this->store->ownersDue($registrars, $now, self::OWNERS_PER_RUN) as $domain) {
            if ($read > 0) {
                ($this->sleep)(1000);
            }
            $read++;
            try {
                $email = $this->listers[$domain['registrar']]->ownerEmail($domain['name']);
                $hint = OwnerHint::of($email);
                $usable = $hint === null || $email === null ? null : strtolower($email);
                $this->store->saveOwner(
                    $domain['id'],
                    $hint,
                    $usable === null ? null : $this->hash?->of($usable),
                    $this->hash?->keyId,
                    $usable === null ? null : hash('sha256', $usable),
                    $now,
                    $now->modify('+7 days'),
                );
            } catch (RegistrarListFailed $e) {
                if ($e->stopsRegistrar()) {
                    // Not this domain's fault: it stays due and the registrar rests.
                    $this->paused[$domain['registrar']] = $now->modify('+' . self::PAUSE_MINUTES . ' minutes');
                    $this->logger?->warning('domains.existing_registrar_paused', ['registrar' => $domain['registrar'], 'code' => $e->reason]);
                } else {
                    $this->store->ownerFailed($domain['id'], $now->modify('+1 hour'));
                }

                // A slow or failing registrar must not hold up the worker's other jobs: the rest wait for the next run.
                break;
            }
        }

        return $read;
    }

    /** @param array<string, string|int> $details */
    private function record(string $outcome, array $details): void
    {
        $this->audit->record(AuditEventType::EXISTING_DOMAINS_SYNCED, $outcome, ClientContext::ip('0.0.0.0'), details: $details);
    }
}
