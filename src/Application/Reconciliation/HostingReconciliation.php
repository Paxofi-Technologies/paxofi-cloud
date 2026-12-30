<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Reconciliation\Difference;
use PaxofiCloud\Domain\Reconciliation\DifferenceKind;
use PaxofiCloud\Domain\Reconciliation\Source;

/** Compares each hosting server's accounts with our services, one server a call (THREAT-MODEL-RECONCILIATION.md RC-7). It changes nothing on either side. */
final readonly class HostingReconciliation
{
    private const int QUIET_SECONDS = 600;

    public function __construct(private HostingServerStore $servers, private HostingAccountLister $lister, private OurHosting $hosting, private NightlyRun $night, private Clock $clock)
    {
    }

    /** @return int servers compared, 0 or 1 */
    public function runOnce(): int
    {
        if (!$this->night->looks(Area::Hosting)) {
            return 0;
        }
        $servers = [];
        $sources = [];
        foreach ($this->servers->all() as $server) {
            if ($server->state->isRead()) {
                $source = new Source('hosting:' . $server->id, Area::Hosting, $server->name);
                $servers[$source->id] = $server;
                $sources[] = $source;
            }
        }
        $source = $this->night->due(Area::Hosting, $sources);
        if ($source === null) {
            return 0;
        }
        $started = $this->clock->now();
        try {
            $comparison = $this->compare($servers[$source->id], $started);
        } catch (HostingServerUnreadable $e) {
            $this->night->failed($source, $e->reason);

            return 1;
        }
        $this->night->completed($source, $comparison, $started);

        return 1;
    }

    /** @throws HostingServerUnreadable */
    private function compare(HostingServer $server, \DateTimeImmutable $started): Comparison
    {
        $there = [];
        foreach ($this->lister->accounts($server) as $account) {
            $there[$account->userName] = $account;
        }
        // Read after the list: a service is written before its account is made, so an account without one is really unknown.
        $ours = $this->hosting->onServer($server->id, $started->modify('-' . self::QUIET_SECONDS . ' seconds'));
        $found = [];
        foreach ($there as $user => $account) {
            $service = $ours[$user] ?? null;
            $subject = $account->domain . ' (' . $user . ')';
            if ($service === null) {
                $found[] = new Difference(DifferenceKind::HostingNotOurs, $subject, 'no such service', $account->stopped ? 'stopped' : 'active');
            } elseif (!$service['settled']) {
                continue;
            } elseif ($service['state'] === 'removed' || $service['state'] === 'abandoned') {
                $found[] = new Difference(DifferenceKind::HostingLeftOver, $subject, $service['state'] === 'removed' ? 'deleted' : 'never started', $account->stopped ? 'stopped' : 'active');
            } elseif (($service['state'] !== 'active') !== $account->stopped) {
                // An ended account is kept stopped until its deletion is approved (HO-82).
                $found[] = new Difference(DifferenceKind::HostingStopped, $subject, ['active' => 'active', 'terminated' => 'ended'][$service['state']] ?? 'stopped', $account->stopped ? 'stopped' : 'active');
            }
        }
        foreach ($ours as $user => $service) {
            if ($service['settled'] && !isset($there[$user]) && in_array($service['state'], ['active', 'suspended', 'terminated'], true)) {
                $found[] = new Difference(DifferenceKind::HostingNotThere, $service['domain'] . ' (' . $user . ')', ['active' => 'active', 'terminated' => 'ended, kept for now'][$service['state']] ?? 'stopped', 'no such account');
            }
        }

        return new Comparison($found, count($there), closesOthers: true);
    }
}
