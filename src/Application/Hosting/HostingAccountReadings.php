<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingReadingStore;
use PaxofiCloud\Application\Contracts\HostingServerPaused;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Contracts\HostingSiteProbe;
use PaxofiCloud\Domain\Hosting\SiteCertificate;
use PaxofiCloud\Domain\Hosting\SiteDns;

/**
 * Reads one hosting account a call (THREAT-MODEL-HOSTING.md HO-19 to HO-21,
 * HO-36, HO-37): its usage every 6 hours, then where its domain points and
 * which certificate a visitor gets. A new account whose domain or
 * certificate is not ready yet is looked at every 30 minutes for a week.
 * When something does not answer, the last good reading and its time stay.
 */
final readonly class HostingAccountReadings
{
    public const int EVERY_SECONDS = 21_600;
    public const int SOON_SECONDS = 1_800;
    private const int SETTLING_SECONDS = 604_800;
    /** HO-20: the server also renews by itself; this only helps a domain that has just been pointed here. */
    private const int CERTIFICATE_ASK_SECONDS = 86_400;

    public function __construct(
        private HostingReadingStore $readings,
        private HostingServerStore $servers,
        private HostingAccounts $accounts,
        private HostingSiteProbe $probe,
        private HostingWriteGuard $guard,
        private Clock $clock,
    ) {
    }

    /** @return int accounts read, 0 or 1 */
    public function runOnce(): int
    {
        $due = $this->readings->due($this->clock->now(), $this->accounts->simulated());
        if ($due === null) {
            return 0;
        }
        $this->readings->save($due->serviceId, $this->read($due));

        return 1;
    }

    private function read(DueHostingReading $due): HostingReading
    {
        $now = $this->clock->now();
        $last = $due->last;
        [$usage, $readAt, $triedAt, $code] = [$last?->usage, $last?->usageReadAt, $last?->usageTriedAt, $last?->usageCode];
        $server = $this->servers->find($due->serverId);
        // A failure is tried again in 30 minutes, so one missed answer does not cost 6 hours.
        if ($server !== null && ($code !== null || $triedAt === null || self::age($triedAt, $now) >= self::EVERY_SECONDS)) {
            $triedAt = $now;
            try {
                [$usage, $readAt, $code] = [$this->accounts->usage($server, $due->userName), $now, null];
            } catch (HostingServerPaused) {
                $code = 'server_paused';
            } catch (HostingServerUnreadable $e) {
                $code = $e->reason;
            } catch (\InvalidArgumentException) {
                $code = HostingServerUnreadable::BAD_ANSWER;
            }
        }
        $new = self::age($due->activatedAt, $now) < self::SETTLING_SECONDS;
        $mail = $last?->mail;
        // HO-79: with each new usage; a new account's key is asked for again until the server has made one.
        if ($server !== null && $code === null && $usage !== null && ($readAt === $now || ($new && $mail?->key === null))) {
            try {
                $mail = $this->accounts->mail($server, $due->userName, $due->domain);
            } catch (HostingServerPaused|HostingServerUnreadable) {
                // What was read before stays; the usage is good without it.
            }
        }
        [$dns, $dnsAt, $certificate, $certificateAt, $askedAt] = [$last?->dns, $last?->dnsCheckedAt, $last?->certificate, $last?->certificateCheckedAt, $last?->certificateAskedAt];
        $found = $usage === null ? null : $this->probe->addresses($due->domain);
        if ($usage !== null && $found !== null) {
            [$dns, $dnsAt] = [SiteDns::compare($found, $usage->address), $now];
            // HO-37: only our own server is asked; a certificate somewhere else is not ours to judge.
            [$certificate, $certificateAt] = $dns === SiteDns::Here ? [$this->probe->certificate($due->domain, $usage->address), $now] : [null, null];
            if ($server !== null && $certificate !== null && $certificate->state !== SiteCertificate::VALID
                && ($askedAt === null || self::age($askedAt, $now) >= self::CERTIFICATE_ASK_SECONDS) && $this->guard->allows()) {
                try {
                    $this->accounts->startCertificateCheck($server, $due->userName);
                    $askedAt = $now;
                } catch (HostingServerPaused|HostingServerUnreadable) {
                    // The next look asks again.
                }
            }
        }
        $ready = $dns === SiteDns::Here && $certificate?->state === SiteCertificate::VALID;
        $soon = $code !== null || ($new && (!$ready || $mail?->key === null));

        return new HostingReading(
            $now->modify('+' . ($soon ? self::SOON_SECONDS : self::EVERY_SECONDS) . ' seconds'),
            $triedAt,
            $code,
            $usage,
            $readAt,
            $dns,
            $dnsAt,
            $certificate,
            $certificateAt,
            $askedAt,
            $mail,
        );
    }

    private static function age(\DateTimeImmutable $then, \DateTimeImmutable $now): int
    {
        return $now->getTimestamp() - $then->getTimestamp();
    }
}
