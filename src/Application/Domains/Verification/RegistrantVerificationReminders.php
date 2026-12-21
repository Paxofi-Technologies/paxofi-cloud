<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Verification;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;

/**
 * Our own reminders to confirm the registrant email with the registrar
 * (THREAT-MODEL-PROVISIONING.md PV-330, PV-T158). ICANN's rules make the
 * registrar email the registrant after a registration or transfer, and
 * suspend the domain if the address is not confirmed within 15 days. The
 * registrar sends that email, not us; we only remind the account owner, on
 * day 1 and day 7, to look for it. Never for `.ng` names (PV-329). Runs
 * inside the provisioning worker, at most once every 15 minutes, reads our
 * records only and never calls a registrar (PV-333).
 */
final class RegistrantVerificationReminders
{
    public const int INTERVAL_SECONDS = 900;
    public const int BATCH = 100;
    /** ICANN's window to confirm the registrant email. */
    public const int DEADLINE_DAYS = 15;
    public const string DAY_1 = 'd1';
    public const string DAY_7 = 'd7';

    private ?\DateTimeImmutable $lastRun = null;

    public function __construct(
        private readonly VerificationReminderStore $store,
        private readonly EmailOutbox $outbox,
        private readonly Clock $clock,
        private readonly ?Logger $logger = null,
    ) {
    }

    /** The stage due at $now, latest first, or null outside day 1 to the deadline. */
    public static function dueStage(\DateTimeImmutable $startedAt, \DateTimeImmutable $now): ?string
    {
        if ($now >= self::deadline($startedAt)) {
            return null;
        }
        if ($now >= $startedAt->modify('+7 days')) {
            return self::DAY_7;
        }

        return $now >= $startedAt->modify('+1 day') ? self::DAY_1 : null;
    }

    public static function deadline(\DateTimeImmutable $startedAt): \DateTimeImmutable
    {
        return $startedAt->modify('+' . self::DEADLINE_DAYS . ' days');
    }

    public static function isStage(string $stage): bool
    {
        return $stage === self::DAY_1 || $stage === self::DAY_7;
    }

    /** @return int reminders recorded in this pass (0 when not yet due to run) */
    public function runOnce(): int
    {
        $now = $this->clock->now();
        if ($this->lastRun !== null && $now < $this->lastRun->modify('+' . self::INTERVAL_SECONDS . ' seconds')) {
            return 0;
        }
        $this->lastRun = $now;
        $recorded = 0;
        foreach ($this->store->due($now, self::BATCH) as $domain) {
            // The stage is decided here from the time already passed; the store's query only narrows.
            $stage = self::dueStage($domain->startedAt, $now);
            if ($stage === null || self::isNg($domain->name)) {
                continue;
            }
            $email = $domain->ownerEmail === null ? null : $this->email($domain, $stage);
            if ($this->store->record($domain, $stage, $now, $email)) {
                $recorded++;
                if ($email === null) {
                    $this->logger?->warning('domains.verification_reminder_no_recipient', ['domain_id' => $domain->domainId, 'stage' => $stage]);
                }
            }
        }

        return $recorded;
    }

    /** PV-329: NiRA's own rules apply to `.ng` names. */
    public static function isNg(string $name): bool
    {
        return str_ends_with(strtolower($name), '.ng');
    }

    /** @return (\Closure(): void)|null null when the stored address is not usable */
    private function email(UnverifiedDomain $domain, string $stage): ?\Closure
    {
        try {
            $to = new EmailAddress((string) $domain->ownerEmail);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return function () use ($to, $domain, $stage): void {
            $this->outbox->enqueue($to, EmailTemplates::DOMAIN_VERIFICATION_REMINDER, [
                'name' => $domain->ownerName,
                'domain' => $domain->name,
                'registrar' => $domain->registrar,
                'stage' => $stage,
                'deadline' => self::deadline($domain->startedAt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
            ]);
        };
    }
}
