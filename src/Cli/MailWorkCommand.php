<?php

declare(strict_types=1);

namespace PaxofiCloud\Cli;

use Paxofi\Core\Contracts\Command;
use PaxofiCloud\Application\Audit\AuditContextRetention;
use PaxofiCloud\Application\Email\DeliveryAlerts;
use PaxofiCloud\Application\Email\EmailRetention;
use PaxofiCloud\Application\Abuse\AbuseWatch;
use PaxofiCloud\Application\Support\SupportWatch;
use PaxofiCloud\Infrastructure\Email\EmailWorker;

/**
 * `bin/paxoficloud mail:work [--once] [--max-seconds=N]` — sends queued email.
 * Runs for a bounded time (default one hour) and exits so the container
 * restarts it with fresh memory and configuration. Once per process, during
 * the daily retention hour, it also deletes old finished rows (email threat
 * model E-16); a retention failure is reported and sending carries on. Every
 * 15 minutes it checks the delivery rates for staff alerts (E-17), and every
 * hour Brevo's remaining credits (E-18). In the
 * same daily hour it also purges audit request context older than 180 days
 * (identity threat model T-51, §6.14), with the same failure rule. Every five
 * minutes it looks for support tickets past their first answer target, and with
 * the retention run it deletes those closed 3 years ago (THREAT-MODEL-SUPPORT.md
 * SU-8, SU-12).
 */
final readonly class MailWorkCommand implements Command
{
    /**
     * @param \Closure(): EmailWorker $worker built lazily so secrets are read only when it runs
     * @param (\Closure(int): void)|null $sleep
     * @param (\Closure(): EmailRetention)|null $retention the daily clean-up (E-16), also built lazily
     * @param (\Closure(): DeliveryAlerts)|null $alerts the delivery alerts (E-17), also built lazily
     * @param (\Closure(): AuditContextRetention)|null $auditContext the daily audit context purge (T-51), also built lazily
     * @param (\Closure(): SupportWatch)|null $support support ticket targets and retention, also built lazily
     * @param (\Closure(): AbuseWatch)|null $abuse the same for abuse reports (THREAT-MODEL-ABUSE-REPORTS.md AB-10, AB-15)
     */
    public function __construct(
        private \Closure $worker,
        private Console $console,
        private ?\Closure $sleep = null,
        private ?\Closure $retention = null,
        private ?\Closure $alerts = null,
        private ?\Closure $auditContext = null,
        private ?\Closure $support = null,
        private ?\Closure $abuse = null,
    ) {
    }

    public function name(): string
    {
        return 'mail:work';
    }

    public function execute(array $arguments): int
    {
        $once = in_array('--once', $arguments, true);
        $maxSeconds = 3600;
        foreach ($arguments as $argument) {
            if (preg_match('/^--max-seconds=(\d{1,6})$/', (string) $argument, $m) === 1) {
                $maxSeconds = max(1, (int) $m[1]);
            }
        }

        try {
            $worker = ($this->worker)();
        } catch (\InvalidArgumentException $e) {
            $this->console->error('Mail worker is not configured: ' . $e->getMessage());

            return 1;
        }

        $sleep = $this->sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $deadline = time() + $maxSeconds;
        $retention = null;
        $retentionDone = $once || $this->retention === null;
        $auditContext = null;
        $auditContextDone = $once || $this->auditContext === null;
        $nextAlertCheck = $once || $this->alerts === null ? null : time();
        $nextQuotaCheck = $nextAlertCheck;
        $nextSupportCheck = $once || ($this->support === null && $this->abuse === null) ? null : time();
        do {
            $processed = $worker->runOnce();
            if ($nextAlertCheck !== null && time() >= $nextAlertCheck && $this->alerts !== null) {
                $nextAlertCheck = time() + DeliveryAlerts::CHECK_EVERY_SECONDS;
                try {
                    ($this->alerts)()->checkRates();
                } catch (\Throwable $e) {
                    // Alerts never stop mail (E-17).
                    $this->console->error('Email delivery alerts failed: ' . $e::class);
                }
            }
            if ($nextQuotaCheck !== null && time() >= $nextQuotaCheck && $this->alerts !== null) {
                $nextQuotaCheck = time() + DeliveryAlerts::QUOTA_CHECK_EVERY_SECONDS;
                try {
                    ($this->alerts)()->checkQuota();
                } catch (\Throwable $e) {
                    // A quota check never stops mail (E-18, M-38).
                    $this->console->error('Email quota check failed: ' . $e::class);
                }
            }
            if ($nextSupportCheck !== null && time() >= $nextSupportCheck) {
                $nextSupportCheck = time() + SupportWatch::CHECK_EVERY_SECONDS;
                // Neither ever stops mail (SU-8, AB-10), nor the other.
                foreach (['Support ticket' => $this->support, 'Abuse report' => $this->abuse] as $what => $watch) {
                    try {
                        $watch === null || $watch()->checkTargets();
                    } catch (\Throwable $e) {
                        $this->console->error($what . ' check failed: ' . $e::class);
                    }
                }
            }
            if (!$retentionDone && $this->retention !== null) {
                try {
                    $retention ??= ($this->retention)();
                    if ($retention->isDue()) {
                        $retentionDone = true;
                        $this->retain($retention);
                    }
                } catch (\Throwable $e) {
                    // Mail keeps flowing; the next process tries again (M-27).
                    $retentionDone = true;
                    $this->console->error('Email retention failed: ' . $e::class);
                }
            }
            if (!$auditContextDone && $this->auditContext !== null) {
                try {
                    $auditContext ??= ($this->auditContext)();
                    if ($auditContext->isDue()) {
                        $auditContextDone = true;
                        if ($auditContext->run()->failed) {
                            $this->console->error('Audit context purge stopped early; see the audit.context_retention_failed log line.');
                        }
                    }
                } catch (\Throwable $e) {
                    // Mail keeps flowing; the next process tries again (T-51).
                    $auditContextDone = true;
                    $this->console->error('Audit context purge failed: ' . $e::class);
                }
            }
            if ($once) {
                $this->console->line(sprintf('Processed %d email(s).', $processed));

                return 0;
            }
            if ($processed === 0) {
                $sleep(2);
            }
        } while (time() < $deadline);

        return 0;
    }

    private function retain(EmailRetention $retention): void
    {
        $run = $retention->run();
        if ($run->failed) {
            $this->console->error('Email retention stopped early; see the email.retention_failed log line.');
        }
        foreach (['Support ticket' => $this->support, 'Abuse report' => $this->abuse] as $what => $watch) {
            try {
                $watch === null || $watch()->deleteOld();
            } catch (\Throwable $e) {
                $this->console->error($what . ' retention failed: ' . $e::class);
            }
        }
    }
}
