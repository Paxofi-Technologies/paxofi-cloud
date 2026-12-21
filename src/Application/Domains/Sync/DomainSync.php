<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Sync;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ProviderCircuit;

/**
 * The daily domain sync with the registrars (THREAT-MODEL-PROVISIONING.md
 * section 4.36, PV-302 to PV-311). In the provisioning worker, at most every
 * 15 minutes, up to 40 domains a run, the domains read longest ago first,
 * each again after 24 hours (a week once gone). A registrar whose breaker is
 * open is skipped, and the sync never reports to the breaker, so it can never
 * pause registrations (PV-303). It only reads: no registrar write, no money,
 * no change to an order or a renewal.
 *
 * Two "not at registrar" answers at least 12 hours apart mark the domain
 * gone (PV-306); a later "found" clears it. An expiry that differs from ours
 * by more than 2 days on two reads in a row is reported once per expiry
 * (PV-307). Staff are told through $tell; every change of state is audited
 * (PV-310). A failure is logged by class only and tried again next time.
 * Where the registrar reports it, the registrant's email verification is
 * read too, as a second paced read, while it still matters (PV-331).
 */
final class DomainSync
{
    public const int INTERVAL_SECONDS = 900;
    public const int BATCH = 40;
    public const int READ_AGAIN_HOURS = 24;
    public const int GONE_READ_AGAIN_DAYS = 7;
    public const int GONE_AFTER_HOURS = 12;
    public const int DIFFERS_DAYS = 2;
    /** Grace and redemption are over long before this, so an older domain is not ours to read. */
    public const int EXPIRED_DAYS = 90;
    private const int GAP_MILLISECONDS = 1000;

    private ?\DateTimeImmutable $lastRun = null;
    /** @var array<string, DomainReader> */
    private readonly array $readers;

    /**
     * @param list<DomainReader> $readers
     * @param \Closure(string, SyncDomain, ?\DateTimeImmutable): void $tell staff alert: 'gone' or 'differs', the domain, the registry expiry
     * @param \Closure(int): void $pause sleeps this many milliseconds (PV-311)
     * @param \Closure(): float $monotonic seconds, for the pause between reads
     */
    public function __construct(
        private readonly DomainSyncStore $store,
        array $readers,
        private readonly ProviderCircuit $circuit,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        private readonly \Closure $tell,
        private readonly \Closure $pause,
        private readonly \Closure $monotonic,
        private readonly ?Logger $logger = null,
    ) {
        $byKey = [];
        foreach ($readers as $reader) {
            $byKey[SyncDomain::readerKey($reader->provider(), $reader->simulated())] = $reader;
        }
        $this->readers = $byKey;
    }

    /** @return int domains read */
    public function runOnce(): int
    {
        $now = $this->clock->now();
        if ($this->readers === [] || ($this->lastRun !== null && $now < $this->lastRun->modify('+' . self::INTERVAL_SECONDS . ' seconds'))) {
            return 0;
        }
        $this->lastRun = $now;
        try {
            return $this->sweep($now);
        } catch (\Throwable $e) {
            $this->logger?->error('domains.sync_failed', ['exception' => $e::class]);

            return 0;
        }
    }

    private function sweep(\DateTimeImmutable $now): int
    {
        $due = $this->store->due(
            array_keys($this->readers),
            $now->modify('-' . self::READ_AGAIN_HOURS . ' hours'),
            $now->modify('-' . self::GONE_READ_AGAIN_DAYS . ' days'),
            $now->modify('-' . self::EXPIRED_DAYS . ' days'),
            self::BATCH,
        );
        /** @var array<string, true> $stopped registrars not read again this run */
        $stopped = [];
        /** @var array<string, float> $lastCall registrar => monotonic time of its last read */
        $lastCall = [];
        $read = 0;
        foreach ($due as $domain) {
            $reader = $this->readers[$domain->key()] ?? null;
            if ($reader === null || isset($stopped[$domain->registrar])) {
                continue;
            }
            // PV-303: a registrar that is down is left alone; its breaker is never told about these reads.
            if ($this->circuit->wait($domain->registrar) > 0) {
                $stopped[$domain->registrar] = true;
                continue;
            }
            $this->pace($lastCall, $domain->registrar);
            $reading = $reader->readDomain($domain->name, $domain->expiresAt);
            $lastCall[$domain->registrar] = ($this->monotonic)();
            $read++;
            $verification = null;
            if ($reading->outcome === DomainReading::FOUND && $reading->registrantHandle !== null
                && $domain->wantsVerification && $reader instanceof VerificationReader) {
                // PV-331: a second read for the registrant's verification, paced like any other.
                $this->pace($lastCall, $domain->registrar);
                $verification = $reader->readVerification($domain->name, $reading->registrantHandle);
                $lastCall[$domain->registrar] = ($this->monotonic)();
            }
            $this->store->save($this->next($domain, $reading, $verification, $this->clock->now()));
            if ($reading->stopsRegistrar()) {
                // PV-308, PV-311: a credential problem or a rate limit ends that registrar's reads for the run.
                $stopped[$domain->registrar] = true;
                $this->logger?->warning('domains.sync_registrar_stopped', ['registrar' => $domain->registrar, 'code' => $reading->code]);
            }
        }

        return $read;
    }

    /**
     * PV-311: at most one read a second per registrar.
     *
     * @param array<string, float> $lastCall
     */
    private function pace(array $lastCall, string $registrar): void
    {
        if (isset($lastCall[$registrar])) {
            $waitMs = (int) ceil(self::GAP_MILLISECONDS - (($this->monotonic)() - $lastCall[$registrar]) * 1000);
            if ($waitMs > 0) {
                ($this->pause)(min(self::GAP_MILLISECONDS, $waitMs));
            }
        }
    }

    /** The state after this reading, with its audit events and staff alerts. */
    private function next(SyncDomain $domain, DomainReading $reading, ?RegistrantVerification $verification, \DateTimeImmutable $now): RegistryRead
    {
        $last = $domain->last;
        $expiry = $last?->registryExpiry;
        $missingSince = $last?->missingSince;
        $goneAt = $last?->goneAt;
        $differs = $last?->differsExpiry;
        $told = $last?->differsToldExpiry;
        $unknownSince = $last?->unknownSince;

        if ($reading->outcome === DomainReading::FOUND && $reading->expiry !== null) {
            $expiry = self::day($reading->expiry);
            $missingSince = null;
            $unknownSince = null;
            if ($goneAt !== null) {
                $goneAt = null;
                $this->record(AuditEventType::DOMAIN_REGISTRY_BACK, $domain, []);
            }
            $ours = self::day($domain->expiresAt);
            if (abs(intdiv($expiry->getTimestamp() - $ours->getTimestamp(), 86400)) > self::DIFFERS_DAYS) {
                // PV-307: two reads in a row with the same different expiry, told once for that expiry.
                if (self::sameDay($differs, $expiry) && !self::sameDay($told, $expiry)) {
                    $told = $expiry;
                    $this->record(AuditEventType::DOMAIN_REGISTRY_EXPIRY_DIFFERS, $domain, ['ours' => $ours->format('Y-m-d'), 'registry' => $expiry->format('Y-m-d')]);
                    ($this->tell)('differs', $domain, $expiry);
                }
                $differs = $expiry;
            } else {
                $differs = null;
            }
        } elseif ($reading->outcome === DomainReading::NOT_AT_REGISTRAR) {
            $unknownSince = null;
            $differs = null;
            if ($missingSince === null) {
                $missingSince = $now;
            } elseif ($goneAt === null && $now >= $missingSince->modify('+' . self::GONE_AFTER_HOURS . ' hours')) {
                // PV-306: one answer alone never hides a customer's domain.
                $goneAt = $now;
                $this->record(AuditEventType::DOMAIN_REGISTRY_GONE, $domain, []);
                ($this->tell)('gone', $domain, null);
            }
        } else {
            $unknownSince ??= $now;
        }

        // PV-331: a new verification answer replaces the last; no answer keeps it.
        return new RegistryRead(
            $domain->id,
            $now,
            $reading->storedCode(),
            $expiry,
            $missingSince,
            $goneAt,
            $differs,
            $told,
            $unknownSince,
            $verification !== null ? $now : $last?->verificationReadAt,
            $verification !== null ? $verification->verified : $last?->verified,
            $verification !== null ? ($verification->verified ? $verification->verifiedAt : null) : $last?->verifiedAt,
        );
    }

    /** @param array<string, string> $extra */
    private function record(string $type, SyncDomain $domain, array $extra): void
    {
        $this->audit->record($type, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $domain->accountId, details: ['domain' => $domain->id, 'registrar' => $domain->registrar] + $extra);
    }

    private static function sameDay(?\DateTimeImmutable $a, \DateTimeImmutable $b): bool
    {
        return $a !== null && $a->format('Y-m-d') === $b->format('Y-m-d');
    }

    private static function day(\DateTimeImmutable $at): \DateTimeImmutable
    {
        return new \DateTimeImmutable($at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'), new \DateTimeZone('UTC'));
    }
}
