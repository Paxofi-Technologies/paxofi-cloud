<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingLinkSealer;
use PaxofiCloud\Application\Contracts\HostingOpeningStore;
use PaxofiCloud\Application\Contracts\HostingServerPaused;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Contracts\HostingServiceStore;
use PaxofiCloud\Domain\Hosting\CpanelLink;
use PaxofiCloud\Domain\Hosting\ServiceState;

/**
 * Answers "Open cPanel" (THREAT-MODEL-HOSTING.md HO-16 to HO-18): asks the
 * service's own server for a session of the user on our row, checks the link
 * and seals it. The link is never logged or kept unsealed.
 */
final readonly class HostingOpenWorker
{
    private const int PER_RUN = 5;
    /** Rows nobody came back for. */
    private const int KEEP_SECONDS = 300;

    public function __construct(
        private HostingOpeningStore $openings,
        private HostingServiceStore $services,
        private HostingServerStore $servers,
        private HostingAccounts $accounts,
        private HostingLinkSealer $sealer,
        private Clock $clock,
    ) {
    }

    public function runOnce(): int
    {
        $now = $this->clock->now();
        $this->openings->purge($now->modify('-' . self::KEEP_SECONDS . ' seconds'));
        $due = $this->openings->due($now->modify('-' . CustomerHosting::LINK_SECONDS . ' seconds'), self::PER_RUN);
        foreach ($due as $opening) {
            [$code, $link] = $this->link($opening);
            $this->openings->answer($opening->id, $code, $link === null ? null : $this->sealer->seal($opening->publicKey, $link), $this->clock->now());
        }

        return count($due);
    }

    /** @return array{string, ?string} */
    private function link(HostingOpening $opening): array
    {
        // Read again: the service may have been suspended since the button was pressed.
        $service = $this->services->find($opening->accountId, $opening->serviceId);
        $server = $service === null ? null : $this->servers->find($service->serverId);
        if ($service === null || $server === null || $service->state !== ServiceState::Active || $service->simulated !== $this->accounts->simulated()) {
            return [HostingOpenRefused::NOT_ACTIVE, null];
        }
        try {
            $link = CpanelLink::checked($this->accounts->openLink($server, $service->userName, $opening->app), $server->hostName);
        } catch (HostingServerPaused|HostingServerUnreadable) {
            return ['server_unavailable', null];
        }

        return $link === null ? ['link_refused', null] : [HostingOpening::READY, $link];
    }
}
