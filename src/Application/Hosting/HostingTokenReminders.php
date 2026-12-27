<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\ProviderCredentialStatus;
use PaxofiCloud\Domain\Providers\ProviderConnection;

/**
 * Warns staff before a hosting server's token runs out (THREAT-MODEL-HOSTING.md
 * HO-5, HO-78): 30, 14 and 7 days before, then every day from 3 days before
 * until it is replaced. The alert itself is sent once a day per server.
 */
final readonly class HostingTokenReminders
{
    private const array DAYS = [30, 14, 7];
    private const int DAILY_FROM = 3;

    /** @param \Closure(string, string, string, int, bool): void $alert server ID, server name, expiry date, whole days left (0 or less once it has run out), whether it is the token for deleting (HO-88) */
    public function __construct(private HostingServerStore $servers, private ProviderCredentialStatus $credentials, private Clock $clock, private \Closure $alert)
    {
    }

    public function runOnce(): void
    {
        $servers = array_filter($this->servers->all(), static fn ($s): bool => $s->state->isRead());
        if ($servers === []) {
            return;
        }
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $tokens = $this->credentials->configured();
        foreach ($servers as $server) {
            foreach ([ProviderConnection::Whm, ProviderConnection::WhmDelete] as $provider) {
                $expires = $tokens[$provider->credentialId('prod', $server->id)]['review_due_on'] ?? null;
                if ($expires === null) {
                    continue;
                }
                $days = intdiv($expires->getTimestamp() - $today->getTimestamp(), 86_400);
                if ($days <= self::DAILY_FROM || in_array($days, self::DAYS, true)) {
                    ($this->alert)($server->id, $server->name, $expires->format('Y-m-d'), $days, $provider === ProviderConnection::WhmDelete);
                }
            }
        }
    }
}
