<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\FoundHostingAccount;
use PaxofiCloud\Application\Hosting\NewHostingAccount;
use PaxofiCloud\Domain\Hosting\HostingApp;
use PaxofiCloud\Domain\Hosting\HostingServer;

/**
 * The account calls to a hosting server (THREAT-MODEL-HOSTING.md HO-12 to
 * HO-18). Only the provider worker holds an implementation. Every method
 * throws HostingServerUnreadable with a fixed reason, never the server's text,
 * and HostingServerPaused when the server's breaker is open.
 */
interface HostingAccounts
{
    /** Accounts made here are simulated: nothing exists outside our database. */
    public function simulated(): bool;

    /** WHM `verify_new_username`. */
    public function userNameIsFree(HostingServer $server, string $userName): bool;

    /**
     * WHM `accountsummary`: null when the server has no such user.
     *
     * @phpstan-impure
     */
    public function find(HostingServer $server, string $userName): ?FoundHostingAccount;

    /** WHM `createacct`. Returning says only that the call ended; find() decides whether it worked (HO-14). */
    public function create(HostingServer $server, NewHostingAccount $account): void;

    /** WHM `create_user_session` for cpaneld: a one-time link, unchecked (HO-17). */
    public function openLink(HostingServer $server, string $userName, HostingApp $app): string;
}
