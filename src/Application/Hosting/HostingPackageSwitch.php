<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingServerPaused;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;

/**
 * Gives an account another package (THREAT-MODEL-HOSTING.md HO-43). Like
 * creating one (HO-14): ask, change only when it still has the old package,
 * ask again. Only that second answer counts.
 */
final readonly class HostingPackageSwitch
{
    public const string DONE = 'done';
    public const string OFF = 'hosting_writes_off';
    public const string DIFFERS = 'account_differs';
    public const string REFUSED = 'server_refused';
    public const string UNREACHABLE = 'server_unreachable';
    public const string UNCONFIRMED = 'change_unconfirmed';

    public function __construct(private HostingServerStore $servers, private HostingAccounts $accounts, private HostingWriteGuard $guard)
    {
    }

    /**
     * @return self::*
     * @throws HostingServerPaused
     */
    public function run(HostingService $service, string $from, string $to): string
    {
        $server = $this->servers->find($service->serverId);
        if ($server === null || $service->simulated !== $this->accounts->simulated()) {
            return self::DIFFERS;
        }
        try {
            $found = $this->accounts->find($server, $service->userName);
        } catch (HostingServerUnreadable $e) {
            return $e->reason === HostingServerUnreadable::REFUSED ? self::REFUSED : self::UNREACHABLE;
        }
        if ($found === null || $found->domain !== $service->domain || !in_array($found->package, [$from, $to], true)) {
            return self::DIFFERS;
        }
        if ($found->package === $to) {
            return self::DONE;
        }
        if (!$this->guard->allows()) {
            return self::OFF;
        }
        $refused = false;
        try {
            $this->accounts->changePackage($server, $service->userName, $to);
        } catch (HostingServerUnreadable $e) {
            $refused = $e->reason === HostingServerUnreadable::REFUSED;
        }
        try {
            $found = $this->accounts->find($server, $service->userName);
        } catch (HostingServerUnreadable|HostingServerPaused) {
            return self::UNCONFIRMED;
        }

        return match (true) {
            $found?->package === $to => self::DONE,
            $refused => self::REFUSED,
            default => self::UNCONFIRMED,
        };
    }
}
