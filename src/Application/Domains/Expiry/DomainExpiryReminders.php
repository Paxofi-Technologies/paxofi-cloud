<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Expiry;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Domain\Domains\ExpiryReminder;

/**
 * Emails the account owner before and at a domain's expiry
 * (THREAT-MODEL-PROVISIONING.md §4.27, PV-219 to PV-226). Runs inside the
 * provisioning worker, at most once every 15 minutes per process (PV-224);
 * it reads our records only and never calls a registrar.
 */
final class DomainExpiryReminders
{
    public const int INTERVAL_SECONDS = 900;
    public const int BATCH = 100;

    private ?\DateTimeImmutable $lastRun = null;

    public function __construct(
        private readonly DomainExpiryReminderStore $store,
        private readonly EmailOutbox $outbox,
        private readonly Clock $clock,
        private readonly ?Logger $logger = null,
    ) {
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
            // PV-226: the stage is decided here from the time already passed; the store's query only narrows.
            $stage = ExpiryReminder::dueStage($domain->expiresAt, $domain->graceDays, $now);
            if ($stage === null) {
                continue;
            }
            $email = $domain->ownerEmail === null ? null : $this->email($domain, $stage);
            if ($this->store->record($domain, $stage, $now, $email)) {
                $recorded++;
                if ($email === null) {
                    // PV-222: the domain ID only.
                    $this->logger?->warning('domains.expiry_reminder_no_recipient', ['domain_id' => $domain->domainId, 'stage' => $stage]);
                }
            }
        }

        return $recorded;
    }

    /** @return (\Closure(): void)|null null when the stored address is not usable (PV-222) */
    private function email(ExpiringDomain $domain, string $stage): ?\Closure
    {
        try {
            $to = new EmailAddress((string) $domain->ownerEmail);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return function () use ($to, $domain, $stage): void {
            $this->outbox->enqueue($to, EmailTemplates::DOMAIN_EXPIRY_REMINDER, [
                'name' => $domain->ownerName,
                'domain' => $domain->name,
                'stage' => $stage,
                'expires_at' => $domain->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
                'grace_days' => (string) $domain->graceDays,
            ]);
        };
    }
}
