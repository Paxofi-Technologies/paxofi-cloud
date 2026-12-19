<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\TransferIn;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\Clock;

/**
 * PV-262: purges the sealed codes of transfers that will never be sent: the
 * order expired, was cancelled or ended, or the transfer is 14 days old
 * without being sent. Runs at most every 15 minutes per worker and never
 * holds up jobs.
 */
final class TransferCodePurge
{
    public const int UNSENT_DAYS = 14;
    private const int INTERVAL_SECONDS = 900;
    private ?\DateTimeImmutable $lastRun = null;

    public function __construct(private readonly TransferInStore $store, private readonly Clock $clock, private readonly ?Logger $logger = null)
    {
    }

    public function runOnce(): int
    {
        $now = $this->clock->now();
        if ($this->lastRun !== null && $now < $this->lastRun->modify('+' . self::INTERVAL_SECONDS . ' seconds')) {
            return 0;
        }
        $this->lastRun = $now;
        try {
            return $this->store->purgeAbandoned($now, self::UNSENT_DAYS);
        } catch (\Throwable $e) {
            $this->logger?->error('domains.transfer_code_purge_failed', ['exception' => $e::class]);

            return 0;
        }
    }
}
