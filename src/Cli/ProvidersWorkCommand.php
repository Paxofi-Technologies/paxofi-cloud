<?php

declare(strict_types=1);

namespace PaxofiCloud\Cli;

use PaxofiCloud\Application\Reconciliation\DomainReconciliation;
use PaxofiCloud\Application\Reconciliation\HostingReconciliation;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainWorker;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainSync;
use PaxofiCloud\Application\Hosting\HostingAccountReadings;
use PaxofiCloud\Application\Hosting\HostingCreditRenewalRun;
use PaxofiCloud\Application\Hosting\HostingDeletionRun;
use PaxofiCloud\Application\Hosting\HostingDomainLinker;
use PaxofiCloud\Application\Hosting\HostingDomainProofWorker;
use PaxofiCloud\Application\Hosting\HostingOpenWorker;
use PaxofiCloud\Application\Hosting\HostingPlanChangeWorker;
use PaxofiCloud\Application\Hosting\HostingRenewalRun;
use PaxofiCloud\Application\Hosting\HostingServerReadings;
use PaxofiCloud\Application\Hosting\HostingSuspensionRun;
use PaxofiCloud\Application\Monitoring\NameServerChecks;
use PaxofiCloud\Application\Monitoring\ServiceCheckWorker;
use PaxofiCloud\Application\Monitoring\ServiceDownAlerts;
use PaxofiCloud\Application\Domains\DomainLookupTestWorker;
use PaxofiCloud\Application\Domains\LookupSelfTest;
use PaxofiCloud\Application\Domains\RegistrarCheckWorker;
use PaxofiCloud\Application\Providers\CredentialReviewReminders;
use PaxofiCloud\Application\Provisioning\FulfilmentStarter;
use PaxofiCloud\Application\Provisioning\ProvisioningWorker;
use Paxofi\Core\Contracts\Command;
use PaxofiCloud\Application\Pricing\FxRateUpdater;
use PaxofiCloud\Application\Registrar\DomainCostSync;
use PaxofiCloud\Application\Registrar\ApiCheckRun;
use PaxofiCloud\Application\Registrar\RegistrarApiCheck;
use PaxofiCloud\Application\Registrar\SyncRun;
use PaxofiCloud\Infrastructure\Secrets\CredentialIntakeWorker;

/**
 * `bin/paxoficloud providers:work [--once] [--max-seconds=N]` — the provider
 * worker (THREAT-MODEL-PROVIDER-CONNECTIONS.md PC-6). Today it stores
 * credentials entered in the admin console, runs a registrar's domain cost
 * sync when the admin console asks for one ("Sync now", DR-12), and about
 * once a minute checks whether each registrar's daily sync is due (02:30 WAT;
 * DR-8). The list of registrars is rebuilt at each of those checks, so a
 * registrar whose connection was just entered joins within a minute (NC-9).
 * It refreshes exchange rates once they are 20 hours old (tried at most
 * hourly). It answers customer
 * availability checks and staff lookup tests every loop, and about once a
 * minute moves the daily lookup self-test on by a few extensions (DS-31).
 * Every loop it also starts fulfilment of paid orders and runs due
 * provisioning jobs (THREAT-MODEL-PROVISIONING.md PV-1, PV-14), and moves a
 * Service status Check now on by a few services (THREAT-MODEL-SERVICE-STATUS.md SS-7);
 * once a minute it checks our own DNS servers (SS-14) and emails staff about services that turned Down or came back (SS-9).
 * Runs for a bounded time and exits so the container restarts it fresh. A
 * failing price sync never stops credential intake or another registrar's.
 */
final readonly class ProvidersWorkCommand implements Command
{
    private const int SCHEDULE_CHECK_SECONDS = 60;
    private const int ACCOUNT_READING_SECONDS = 10;
    private const int FX_MAX_AGE_HOURS = 20;

    /**
     * @param \Closure(): CredentialIntakeWorker $intake built lazily so keys are read only when it runs
     * @param (\Closure(): list<DomainCostSync>)|null $prices one price sync per active registrar, also built lazily
     * @param (\Closure(int): void)|null $sleep
     * @param (\Closure(): FxRateUpdater)|null $fx exchange rates, refreshed when the accepted set is a day old (DX-1, DX-5)
     * @param (\Closure(): RegistrarCheckWorker)|null $registrarCheck customer availability checks (DS-13), answered every loop
     * @param (\Closure(): DomainLookupTestWorker)|null $lookupTest staff "Test a lookup" (DS-28), answered every loop
     * @param (\Closure(): LookupSelfTest)|null $selfTest the daily nic.<extension> self-test (DS-31), a few extensions a minute
     * @param (\Closure(): list<RegistrarApiCheck>)|null $apiChecks read-only registrar API checks (GO-10), one per connected registrar
     * @param (\Closure(): FulfilmentStarter)|null $fulfilment starts paid orders (PV-1 to PV-3), every loop
     * @param (\Closure(): ProvisioningWorker)|null $provisioning runs due provisioning jobs (PV-6 to PV-11), every loop
     * @param (\Closure(): ServiceCheckWorker)|null $serviceCheck Service status Check now (SS-7), a few services a loop
     * @param (\Closure(): ServiceDownAlerts)|null $serviceAlerts down and recovery emails (SS-9 to SS-13), at most once a minute
     * @param (\Closure(): NameServerChecks)|null $nameServers checks of ns1 to ns3 (SS-14), once a minute
     * @param (\Closure(): HostingServerReadings)|null $hostingReadings how full each hosting server is (THREAT-MODEL-HOSTING.md HO-2), one server a minute at most
     * @param (\Closure(): HostingDomainProofWorker)|null $hostingProofs customers' "Check now" for a domain held elsewhere (HO-8), every loop
     * @param (\Closure(): HostingOpenWorker)|null $hostingOpens customers' "Open cPanel" (HO-16), every loop
     * @param (\Closure(): HostingAccountReadings)|null $hostingAccounts usage, DNS and certificate of hosting accounts (HO-19 to HO-21), one account every 10 seconds at most
     * @param (\Closure(): HostingPlanChangeWorker)|null $hostingPlanChanges changes of hosting plan (THREAT-MODEL-HOSTING.md HO-41), one step a loop
     * @param (\Closure(): ExistingDomainSync)|null $existingDomains the domains in our registrar accounts (THREAT-MODEL-EXISTING-DOMAINS.md ED-2), a little every loop
     * @param (\Closure(): HostingRenewalRun)|null $hostingRenewals renewal invoices and reminders (THREAT-MODEL-HOSTING.md HO-44, HO-49), every 15 minutes
     * @param (\Closure(): HostingCreditRenewalRun)|null $hostingCreditRenewals renewal invoices paid from account credit (THREAT-MODEL-HOSTING.md HO-46), every 15 minutes
     * @param (\Closure(): HostingSuspensionRun)|null $hostingSuspensions stopping unpaid hosting, bringing it back and ending it (THREAT-MODEL-HOSTING.md HO-50 to HO-56), every loop
     * @param (\Closure(): HostingDeletionRun)|null $hostingDeletions deleting ended accounts that staff approved, one at a time (THREAT-MODEL-HOSTING.md HO-86 to HO-91)
     * @param (\Closure(): CredentialReviewReminders)|null $credentialReviews warnings before a stored key's review date (THREAT-MODEL-DEPLOY-PIPELINE.md SA-1), once an hour
     * @param (\Closure(): OutsideDomainWorker)|null $outsideDomains domains registered elsewhere whose DNS is kept with us (THREAT-MODEL-PROVISIONING.md PV-404, PV-408), every loop
     * @param (\Closure(): list<DomainReconciliation|HostingReconciliation>)|null $reconciliations the nightly comparisons with registrars and hosting servers (THREAT-MODEL-RECONCILIATION.md RC-5, RC-7), one a loop at most
     * @param (\Closure(): HostingDomainLinker)|null $hostingLinks connects a new domain to the hosting bought with it (THREAT-MODEL-HOSTING.md HO-99 to HO-101), with the account readings
     */
    public function __construct(
        private \Closure $intake,
        private Console $console,
        private ?\Closure $sleep = null,
        private ?\Closure $prices = null,
        private ?\Closure $fx = null,
        private ?\Closure $registrarCheck = null,
        private ?\Closure $lookupTest = null,
        private ?\Closure $selfTest = null,
        private ?\Closure $apiChecks = null,
        private ?\Closure $fulfilment = null,
        private ?\Closure $provisioning = null,
        private ?\Closure $serviceCheck = null,
        private ?\Closure $serviceAlerts = null,
        private ?\Closure $nameServers = null,
        private ?\Closure $hostingReadings = null,
        private ?\Closure $hostingProofs = null,
        private ?\Closure $hostingOpens = null,
        private ?\Closure $hostingAccounts = null,
        private ?\Closure $hostingPlanChanges = null,
        private ?\Closure $existingDomains = null,
        private ?\Closure $hostingRenewals = null,
        private ?\Closure $hostingCreditRenewals = null,
        private ?\Closure $hostingSuspensions = null,
        private ?\Closure $hostingDeletions = null,
        private ?\Closure $credentialReviews = null,
        private ?\Closure $outsideDomains = null,
        private ?\Closure $reconciliations = null,
        private ?\Closure $hostingLinks = null,
    ) {
    }

    public function name(): string
    {
        return 'providers:work';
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
            $intake = ($this->intake)();
        } catch (\InvalidArgumentException $e) {
            $this->console->error('Provider worker is not configured: ' . $e->getMessage());

            return 1;
        }

        $sleep = $this->sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $prices = [];
        $apiChecks = [];
        $fxTriedAt = 0;
        $deadline = time() + $maxSeconds;
        $nextScheduleCheck = 0;
        $checks = null;
        $tests = null;
        $starter = null;
        $jobs = null;
        $serviceChecks = null;
        $downAlerts = null;
        $nextSelfTest = 0;
        $nameServerChecks = null;
        $nextNameServerCheck = 0;
        $serverReadings = null;
        $nextServerReading = 0;
        $proofs = null;
        $opens = null;
        $accountReadings = null;
        $nextAccountReading = 0;
        $planChanges = null;
        $renewals = null;
        $existing = null;
        do {
            $handled = $intake->runOnce();
            if ($this->registrarCheck !== null && !$once) {
                try {
                    $checks ??= ($this->registrarCheck)();
                    $handled += $checks->runOnce();
                } catch (\Throwable $e) {
                    // Answers stay "pending" and expire; the search keeps its RDAP result. Names are never logged.
                    $this->console->error('Registrar availability check failed: ' . $e::class);
                }
            }
            if ($this->lookupTest !== null && !$once) {
                try {
                    $tests ??= ($this->lookupTest)();
                    $handled += $tests->runOnce();
                } catch (\Throwable $e) {
                    // The test page shows "no answer" when its 2 minutes run out. Names are never logged.
                    $this->console->error('Lookup test failed: ' . $e::class);
                }
            }
            if ($this->fulfilment !== null && !$once) {
                try {
                    $starter ??= ($this->fulfilment)();
                    $handled += $starter->runOnce();
                } catch (\Throwable $e) {
                    // The order stays 'paid' and is started on the next loop (PV-1).
                    $this->console->error('Fulfilment start failed: ' . $e::class);
                }
            }
            if ($this->provisioning !== null && !$once) {
                try {
                    $jobs ??= ($this->provisioning)();
                    $handled += $jobs->runOnce();
                } catch (\Throwable $e) {
                    // A job claimed before the failure is reclaimed when its lease runs out (PV-7).
                    $this->console->error('Provisioning failed: ' . $e::class);
                }
            }
            if ($this->serviceCheck !== null && !$once) {
                try {
                    $serviceChecks ??= ($this->serviceCheck)();
                    $handled += $serviceChecks->runOnce();
                } catch (\Throwable $e) {
                    // The run stays pending and is abandoned after 10 minutes (SS-7).
                    $this->console->error('Service check failed: ' . $e::class);
                }
            }
            if ($this->nameServers !== null && !$once && time() >= $nextNameServerCheck) {
                $nextNameServerCheck = time() + self::SCHEDULE_CHECK_SECONDS;
                try {
                    $nameServerChecks ??= ($this->nameServers)();
                    $nameServerChecks->run();
                } catch (\InvalidArgumentException $e) {
                    // SS-16: a malformed setting; the message names the setting, never its value.
                    $this->console->error('DNS server check is not configured: ' . $e->getMessage());
                } catch (\Throwable $e) {
                    $this->console->error('DNS server check failed: ' . $e::class);
                }
            }
            if ($this->hostingReadings !== null && !$once && time() >= $nextServerReading) {
                $nextServerReading = time() + self::SCHEDULE_CHECK_SECONDS;
                try {
                    $serverReadings ??= ($this->hostingReadings)();
                    $serverReadings->runOnce();
                } catch (\Throwable $e) {
                    // The last reading goes stale after 30 minutes and the server takes no new accounts (HO-3).
                    $this->console->error('Hosting server reading failed: ' . $e::class);
                }
            }
            if ($this->hostingProofs !== null && !$once) {
                try {
                    $proofs ??= ($this->hostingProofs)();
                    $handled += $proofs->runOnce();
                } catch (\Throwable $e) {
                    // The page keeps saying "checking" and the next loop tries again. Names are never logged.
                    $this->console->error('Hosting domain check failed: ' . $e::class);
                }
            }
            if ($this->outsideDomains !== null && !$once) {
                try {
                    // Built once and kept: it remembers which zone it could not remove.
                    $outside ??= ($this->outsideDomains)();
                    $handled += $outside->runOnce();
                } catch (\Throwable $e) {
                    // The page keeps saying "checking" and the next loop tries again. Names are never logged.
                    $this->console->error('Outside domain check failed: ' . $e::class);
                }
            }
            if ($this->hostingOpens !== null && !$once) {
                try {
                    $opens ??= ($this->hostingOpens)();
                    $handled += $opens->runOnce();
                } catch (\Throwable $e) {
                    // The page gives up after a minute and offers the button again (HO-16).
                    $this->console->error('Opening hosting failed: ' . $e::class);
                }
            }
            if ($this->hostingPlanChanges !== null && !$once) {
                try {
                    $planChanges ??= ($this->hostingPlanChanges)();
                    $handled += $planChanges->runOnce();
                } catch (\Throwable $e) {
                    // Every step can be repeated (HO-43), so the next loop takes it up where it stopped.
                    $this->console->error('Hosting plan change failed: ' . $e::class);
                }
            }
            if ($this->hostingCreditRenewals !== null && !$once) {
                try {
                    // Before the reminders, so nobody is asked to pay an invoice that credit covers. Built once and kept: it remembers when it last ran.
                    $creditRenewals ??= ($this->hostingCreditRenewals)();
                    $creditRenewals->runOnce();
                } catch (\Throwable $e) {
                    // Each try is claimed for its day (HO-46), so the next pass never pays twice.
                    $this->console->error('Hosting renewals from credit failed: ' . $e::class);
                }
            }
            if ($this->hostingRenewals !== null && !$once) {
                try {
                    // Built once and kept: it remembers when it last ran and what it already told staff about.
                    $renewals ??= ($this->hostingRenewals)();
                    $renewals->runOnce();
                } catch (\Throwable $e) {
                    // Each invoice and reminder is made once (HO-44, HO-49), so the next pass can start again.
                    $this->console->error('Hosting renewals failed: ' . $e::class);
                }
            }
            if ($this->hostingSuspensions !== null && !$once) {
                try {
                    // Built once and kept: it remembers when it last looked for services that are due.
                    $suspensions ??= ($this->hostingSuspensions)();
                    $handled += $suspensions->runOnce();
                } catch (\Throwable $e) {
                    // A service stays marked until its server was seen to match (HO-64), so the next loop goes on.
                    $this->console->error('Hosting suspensions failed: ' . $e::class);
                }
            }
            if ($this->hostingDeletions !== null && !$once) {
                try {
                    // Built once and kept: it remembers when it last looked.
                    $deletions ??= ($this->hostingDeletions)();
                    $deletions->runOnce();
                } catch (\Throwable $e) {
                    // What was sent is stored before the call, so it is looked at and never sent again (HO-89).
                    $this->console->error('Hosting deletions failed: ' . $e::class);
                }
            }
            if ($this->credentialReviews !== null && !$once) {
                try {
                    // Built once and kept: it remembers when it last looked.
                    $credentialReviews ??= ($this->credentialReviews)();
                    $credentialReviews->runIfDue();
                } catch (\Throwable $e) {
                    // The next hour looks again; the admin console shows the date meanwhile.
                    $this->console->error('Credential review reminders failed: ' . $e::class);
                }
            }
            if ($this->hostingAccounts !== null && !$once && time() >= $nextAccountReading) {
                // Not counted as work: it is background reading and must not hold up customers' answers.
                $nextAccountReading = time() + self::ACCOUNT_READING_SECONDS;
                try {
                    $accountReadings ??= ($this->hostingAccounts)();
                    $accountReadings->runOnce();
                } catch (\Throwable $e) {
                    // The page keeps the last reading and its time (HO-36). Names are never logged.
                    $this->console->error('Hosting account reading failed: ' . $e::class);
                }
                // After the reading, which brings the server's address and then shows the domain has arrived.
                if ($this->hostingLinks !== null) {
                    try {
                        $links ??= ($this->hostingLinks)();
                        $links->runOnce();
                    } catch (\Throwable $e) {
                        // The next round tries again; the customer's own button does the same.
                        $this->console->error('Connecting hosting domains failed: ' . $e::class);
                    }
                }
            }
            if ($this->existingDomains !== null && !$once) {
                try {
                    // Built once and kept: it remembers which registrar is resting (ED-2).
                    $existing ??= ($this->existingDomains)();
                    $handled += $existing->runOnce();
                } catch (\Throwable $e) {
                    // By class only: a message could hold an owner's details (ED-3).
                    $this->console->error('Existing domains sync failed: ' . $e::class);
                }
            }
            if ($this->reconciliations !== null && !$once) {
                try {
                    // Built once and kept: they remember when they last looked. Background work, like the readings above.
                    $reconciliations ??= ($this->reconciliations)();
                    foreach ($reconciliations as $reconciliation) {
                        $reconciliation->runOnce();
                    }
                } catch (\Throwable $e) {
                    // Not checked: it is tried again, and the page says when it last worked (RC-8). Names are never logged.
                    $this->console->error('Reconciliation failed: ' . $e::class);
                }
            }
            if ($this->serviceAlerts !== null && !$once) {
                try {
                    // Built once and kept, so it can tell when its last check ran (SS-9).
                    $downAlerts ??= ($this->serviceAlerts)();
                    $downAlerts->checkIfDue();
                } catch (\Throwable $e) {
                    // Alerts never stop the worker (SS-13); the page still shows the outage.
                    $this->console->error('Service down alerts failed: ' . $e::class);
                }
            }
            if ($this->selfTest !== null && !$once && time() >= $nextSelfTest) {
                $nextSelfTest = time() + self::SCHEDULE_CHECK_SECONDS;
                try {
                    // Built afresh each time: it reads which extensions are on sale when a pass starts.
                    ($this->selfTest)()->runIfDue();
                } catch (\Throwable $e) {
                    $this->console->error('Lookup self-test failed: ' . $e::class);
                }
            }
            if ($this->prices !== null && !$once) {
                $due = time() >= $nextScheduleCheck;
                if ($due) {
                    $nextScheduleCheck = time() + self::SCHEDULE_CHECK_SECONDS;
                    $prices = $this->pricesSyncs();
                    $apiChecks = $this->apiChecks();
                    // At most one exchange-rate attempt per hour, whether it worked or not.
                    if ($this->fx !== null && time() - $fxTriedAt >= 3600) {
                        $fxTriedAt = time();
                        $this->refreshRates();
                    }
                }
                foreach ($apiChecks as $apiCheck) {
                    $this->runApiCheck($apiCheck);
                }
                foreach ($prices as $sync) {
                    $this->runPrices(static fn (): ?SyncRun => $sync->runIfRequested());
                    if ($due) {
                        $this->runPrices(static fn (): ?SyncRun => $sync->runIfDue());
                    }
                }
            }
            if ($once) {
                $this->console->line(sprintf('Handled %d credential submission(s).', $handled));

                return 0;
            }
            if ($handled === 0) {
                // Short idle wait while customers may be waiting on an availability answer.
                $sleep($this->registrarCheck !== null ? 1 : 3);
            }
        } while (time() < $deadline);

        return 0;
    }

    /** @return list<DomainCostSync> */
    private function pricesSyncs(): array
    {
        if ($this->prices === null) {
            return [];
        }
        try {
            return ($this->prices)();
        } catch (\InvalidArgumentException $e) {
            $this->console->error('Price sync is not configured: ' . $e->getMessage());

            return [];
        } catch (\Throwable $e) {
            $this->console->error('Price sync could not be prepared: ' . $e::class);

            return [];
        }
    }

    private function refreshRates(): void
    {
        try {
            $outcome = $this->fx === null ? null : ($this->fx)()->refreshIfOlderThan(self::FX_MAX_AGE_HOURS);
            if ($outcome !== null) {
                $this->console->line('Exchange rates: ' . $outcome->value . '.');
            }
        } catch (\Throwable $e) {
            $this->console->error('Exchange rate update error: ' . $e::class);
        }
    }

    /** @return list<RegistrarApiCheck> */
    private function apiChecks(): array
    {
        if ($this->apiChecks === null) {
            return [];
        }
        try {
            return ($this->apiChecks)();
        } catch (\Throwable $e) {
            $this->console->error('Registrar API check could not be prepared: ' . $e::class);

            return [];
        }
    }

    private function runApiCheck(RegistrarApiCheck $check): void
    {
        try {
            $run = $check->runIfRequested();
            if ($run instanceof ApiCheckRun) {
                $this->console->line(sprintf('Registrar API check %s: %s, %d of %d calls ok.', $run->provider, $run->failure ?? 'done', $run->ok(), count($run->items)));
            }
        } catch (\Throwable $e) {
            $this->console->error('Registrar API check error: ' . $e::class);
        }
    }

    /** @param \Closure(): ?SyncRun $sync */
    private function runPrices(\Closure $sync): void
    {
        try {
            $run = $sync();
            if ($run !== null) {
                $this->console->line(sprintf('Price sync %s (%s): %s%s.', $run->provider, $run->trigger, $run->outcome, $run->reason === null ? '' : ' (' . $run->reason . ')'));
            }
        } catch (\Throwable $e) {
            $this->console->error('Price sync error: ' . $e::class);
        }
    }
}
