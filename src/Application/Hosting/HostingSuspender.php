<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingServerPaused;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;

/**
 * Suspends an account or brings it back (THREAT-MODEL-HOSTING.md HO-50,
 * HO-52). Like creating one (HO-14): look, act only when needed, look again.
 * Only that second look counts. It cannot delete anything (HO-55).
 */
final readonly class HostingSuspender
{
    public const string DONE = 'done';
    public const string OFF = 'hosting_writes_off';
    public const string DIFFERS = 'account_differs';
    public const string REFUSED = 'server_refused';
    public const string UNREACHABLE = 'server_unreachable';
    public const string UNCONFIRMED = 'change_unconfirmed';
    /** Somebody suspended it on the server itself: we do not know why, so we do not undo it. */
    public const string BY_HAND = 'suspended_by_hand';

    /** How the reasons we give start; an account suspended with any other reason is not ours to bring back. */
    public const string OVERDUE = 'Overdue invoice ';
    public const string NOT_RENEWED = 'Not renewed';
    public const string STOPPED = 'Stopped by PaxofiCloud';

    public function __construct(private HostingServerStore $servers, private HostingAccounts $accounts, private HostingWriteGuard $guard)
    {
    }

    /** Whether we gave this reason, and not somebody on the server itself. */
    public static function isOurs(string $reason): bool
    {
        return str_starts_with($reason, self::OVERDUE) || str_starts_with($reason, self::NOT_RENEWED) || str_starts_with($reason, self::STOPPED);
    }

    /**
     * @param string|null $reason null brings the account back
     * @return self::DONE|self::OFF|self::DIFFERS|self::REFUSED|self::UNREACHABLE|self::UNCONFIRMED|self::BY_HAND
     * @throws HostingServerPaused
     */
    public function run(HostingService $service, ?string $reason): string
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
        if ($found === null || $found->domain !== $service->domain) {
            return self::DIFFERS;
        }
        if (($found->suspendReason !== null) === ($reason !== null)) {
            return self::DONE;
        }
        if ($found->suspendReason !== null && !self::isOurs($found->suspendReason)) {
            return self::BY_HAND;
        }
        if (!$this->guard->allows()) {
            return self::OFF;
        }
        $refused = false;
        try {
            if ($reason === null) {
                $this->accounts->unsuspend($server, $service->userName);
            } else {
                $this->accounts->suspend($server, $service->userName, $reason);
            }
        } catch (HostingServerUnreadable $e) {
            $refused = $e->reason === HostingServerUnreadable::REFUSED;
        }
        try {
            $found = $this->accounts->find($server, $service->userName);
        } catch (HostingServerUnreadable|HostingServerPaused) {
            return self::UNCONFIRMED;
        }

        return match (true) {
            $found !== null && ($found->suspendReason !== null) === ($reason !== null) => self::DONE,
            $refused => self::REFUSED,
            default => self::UNCONFIRMED,
        };
    }
}
