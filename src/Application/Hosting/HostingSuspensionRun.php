<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\HostingClosureStore;
use PaxofiCloud\Application\Contracts\HostingServerPaused;
use PaxofiCloud\Application\Contracts\HostingSuspensionStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Hosting\EndedHosting;
use PaxofiCloud\Domain\Hosting\ServiceState;

/**
 * Stops hosting that is not paid or not renewed, brings it back once it is
 * paid, and ends it (THREAT-MODEL-HOSTING.md HO-50 to HO-53, HO-55, HO-56,
 * HO-64). Reasons are opened every 15 minutes in working hours; making the
 * servers match happens on every loop, so a paid site is back within minutes.
 *
 * Not readonly: it remembers when it last looked for services that are due.
 */
final class HostingSuspensionRun
{
    public const int INTERVAL_SECONDS = 900;
    /** HO-50: nobody's site is stopped for money at night, in Lagos. */
    public const int FROM_HOUR = 9;
    public const int UNTIL_HOUR = 17;
    /** HO-51: more than this many in a day, and more than this share of the running ones, waits for staff. */
    public const int BRAKE_COUNT = 10;
    public const int BRAKE_PERCENT = 10;
    /** A list staff released is used for this long: the rest of the day, or the next working hours. */
    private const int RELEASE_DAYS = 3;
    private const int PER_PASS = 5;
    private const int BATCH = 50;
    /** After this many tries staff hear about a server that does not answer. */
    private const int TRIES_BEFORE_ALERT = 5;
    private const int OFF_SECONDS = 300;
    private const string TIMEZONE = 'Africa/Lagos';

    private ?\DateTimeImmutable $lastLook = null;

    /**
     * @param \Closure(string, string): void $alert tells staff: the order that sold the hosting, a fixed code
     * @param \Closure(int, int): void $held tells staff that nobody was suspended: how many were due, of how many running
     */
    public function __construct(
        private readonly HostingSuspensionStore $store,
        private readonly HostingClosureStore $closures,
        private readonly HostingSuspender $suspender,
        private readonly EmailOutbox $outbox,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        private readonly \Closure $alert,
        private readonly \Closure $held,
        private readonly ?Logger $logger = null,
    ) {
    }

    /** @return int services looked at on a server, ended or warned in this pass */
    public function runOnce(): int
    {
        $now = $this->clock->now();
        $look = $this->lastLook === null || $now >= $this->lastLook->modify('+' . self::INTERVAL_SECONDS . ' seconds');
        $done = 0;
        if ($look) {
            $this->lastLook = $now;
            $this->openDue($now);
            $done += $this->warn($now) + $this->lastWarnings($now);
        }
        $settled = 0;
        while ($settled < self::PER_PASS && ($sync = $this->store->nextSync($now)) !== null) {
            $settled++;
            $this->settle($sync, $now);
        }
        if ($look || $settled > 0) {
            $done += $this->endOver($now);
        }

        return $done + $settled;
    }

    private function openDue(\DateTimeImmutable $now): void
    {
        $local = $now->setTimezone(new \DateTimeZone(self::TIMEZONE));
        if (!self::working($local)) {
            return;
        }
        $due = $this->store->due($now);
        if ($due === []) {
            return;
        }
        $released = $this->store->releasedSince($now->modify('-' . self::RELEASE_DAYS . ' days'));
        foreach (array_intersect($due, $released) as $id) {
            $this->store->open($id, $now);
        }
        $rest = array_values(array_diff($due, $released));
        $day = $local->format('Y-m-d');
        if ($rest === [] || $this->store->heldOn($day)) {
            return;
        }
        // The whole day counts, so a wrong clock cannot switch everybody off a few at a time.
        $today = $this->store->countsSince($local->setTime(0, 0));
        $wanted = count($rest) + $today['stopped'];
        if ($wanted > self::BRAKE_COUNT && $wanted * 100 > $today['running'] * self::BRAKE_PERCENT) {
            $this->store->hold($day, $rest, $wanted, $today['running'], $now);
            $this->audit->record(AuditEventType::HOSTING_SUSPENSIONS_HELD, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), details: ['wanted' => $wanted, 'running' => $today['running'], 'day' => $day]);
            ($this->held)($wanted, $today['running']);

            return;
        }
        foreach ($rest as $id) {
            $this->store->open($id, $now);
        }
    }

    private function settle(HostingSync $sync, \DateTimeImmutable $now): void
    {
        $service = $sync->service;
        if ($sync->reasons === [HostingSuspensionStore::BILLING] && $service->state === ServiceState::Active) {
            $local = $now->setTimezone(new \DateTimeZone(self::TIMEZONE));
            if (!self::working($local)) {
                $morning = $local->setTime(self::FROM_HOUR, 0);
                $this->store->postpone($service->id, $morning > $local ? $morning : $morning->modify('+1 day'), null, false);

                return;
            }
            if (!$this->store->stillDue($service->id, $now)) {
                return;
            }
        }
        try {
            $result = $this->suspender->run($service, $sync->serverReason);
        } catch (HostingServerPaused $e) {
            $this->store->postpone($service->id, $now->modify('+' . $e->seconds . ' seconds'), 'server_paused', false);

            return;
        }
        if ($result === HostingSuspender::DONE) {
            $suspended = $sync->reasons !== [];
            // HO-71: a stop by staff is told in its own words; a service stopped by staff gets no email about money.
            $stage = match (true) {
                $sync->newStop => 'stopped',
                !$suspended => 'back',
                $sync->reasons === [HostingSuspensionStore::BILLING] => 'suspended',
                default => null,
            };
            if ($this->store->settled($service->id, $suspended, $now, $stage === null ? null : $this->email($service->id, $stage), $sync->newStop)) {
                $this->audit->record($suspended ? AuditEventType::HOSTING_SUSPENDED : AuditEventType::HOSTING_UNSUSPENDED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $service->accountId, details: [
                    'service' => $service->id, 'reasons' => $suspended ? implode(',', $sync->reasons) : 'none',
                ]);
            }

            return;
        }
        if ($result === HostingSuspender::OFF) {
            // Somebody turned "Hosting changes" off on purpose; the Hosting accounts page says what waits.
            $this->store->postpone($service->id, $now->modify('+' . self::OFF_SECONDS . ' seconds'), $result, false);

            return;
        }
        $this->store->postpone($service->id, $now->modify('+' . min(self::INTERVAL_SECONDS, 60 * 2 ** min(4, $sync->tries)) . ' seconds'), $result, true);
        if ($sync->tries + 1 >= self::TRIES_BEFORE_ALERT || in_array($result, [HostingSuspender::DIFFERS, HostingSuspender::REFUSED, HostingSuspender::BY_HAND], true)) {
            ($this->alert)($service->orderId, $result);
        }
    }

    private function endOver(\DateTimeImmutable $now): int
    {
        $ended = 0;
        foreach ($this->store->toEnd($now, self::BATCH) as $id) {
            $facts = $this->store->facts($id);
            if ($facts !== null && $this->store->end($id, $now, $this->email($id, $facts->renews ? 'ended' : 'ended_off', $now->modify('+' . EndedHosting::KEEP_DAYS . ' days')))) {
                $ended++;
                $this->audit->record(AuditEventType::HOSTING_ENDED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $facts->accountId, details: [
                    'service' => $id, 'reason' => $facts->renews ? 'unpaid' : 'not_renewed', 'until' => $facts->paidUntil->format('Y-m-d'),
                ]);
            }
        }

        return $ended;
    }

    private function warn(\DateTimeImmutable $now): int
    {
        $warned = 0;
        foreach ($this->store->toWarn($now, self::BATCH) as $id) {
            $facts = $this->store->facts($id);
            if ($facts !== null && $this->store->warned($id, $facts->paidUntil, $now, $this->email($id, 'ending'))) {
                $warned++;
            }
        }

        return $warned;
    }

    /** HO-82: the last word before the files may be deleted, never less than 3 days before. Without anybody to write to it is not sent, and the files stay. */
    private function lastWarnings(\DateTimeImmutable $now): int
    {
        $warned = 0;
        $from = $now->modify('+' . EndedHosting::NOTICE_DAYS . ' days');
        foreach ($this->closures->toNotice($now, self::BATCH) as $id) {
            $email = $this->email($id, 'deleting', $from);
            if ($email !== null && $this->closures->noticed($id, $from, $now, $email)) {
                $warned++;
            }
        }

        return $warned;
    }

    /**
     * @param \DateTimeImmutable|null $keptUntil for a service that has ended
     * @return (\Closure(): void)|null null when there is nobody to write to, or nothing to say
     */
    private function email(string $serviceId, string $stage, ?\DateTimeImmutable $keptUntil = null): ?\Closure
    {
        $facts = $this->store->facts($serviceId);
        // A service that is not renewed gets one email at its end: that it has ended.
        if ($facts === null || ($stage === 'stopped' && $facts->stopCause === null) || ($stage === 'suspended' && ($facts->invoiceNumber === null || $facts->totalMinor === null || $facts->currency === null))) {
            return null;
        }
        try {
            $to = new EmailAddress((string) $facts->ownerEmail);
        } catch (\InvalidArgumentException) {
            $this->logger?->warning('hosting.state_no_recipient', ['service' => $serviceId, 'stage' => $stage]);

            return null;
        }

        return function () use ($to, $facts, $stage, $keptUntil): void {
            $this->outbox->enqueue($to, EmailTemplates::HOSTING_STATE, [
                'name' => $facts->ownerName,
                'stage' => $stage,
                'domain' => $facts->domain,
                'plan' => $facts->planName,
                'paid_until' => $facts->paidUntil->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'extra_days' => (string) $facts->extraDays,
            ] + match ($stage) {
                'stopped' => ['cause' => (string) $facts->stopCause?->value],
                'ended', 'ended_off', 'deleting' => ['kept_until' => (string) $keptUntil?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), 'comeback' => $facts->stopCause === null ? '1' : '0'],
                'back' => ['overdue' => $facts->paidUntil <= $this->clock->now() ? '1' : '0'],
                default => [],
            } + ($stage !== 'suspended' ? [] : ['invoice' => (string) $facts->invoiceNumber, 'total_minor' => (string) $facts->totalMinor, 'currency' => (string) $facts->currency?->value]));
        };
    }

    private static function working(\DateTimeImmutable $local): bool
    {
        $hour = (int) $local->format('G');

        return $hour >= self::FROM_HOUR && $hour < self::UNTIL_HOUR;
    }
}
