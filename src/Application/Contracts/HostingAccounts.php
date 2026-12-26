<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\FoundHostingAccount;
use PaxofiCloud\Application\Hosting\NewHostingAccount;
use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Hosting\HostingApp;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\HostingUsage;
use PaxofiCloud\Domain\Hosting\PackageLimits;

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
     * WHM `listaccts`: null when the server has no such user.
     *
     * @phpstan-impure
     */
    public function find(HostingServer $server, string $userName): ?FoundHostingAccount;

    /** WHM `createacct`. Returning says only that the call ended; find() decides whether it worked (HO-14). */
    public function create(HostingServer $server, NewHostingAccount $account): void;

    /** WHM `listaccts`, `showbw`, and the account's statistics and domains (HO-19, HO-80). */
    public function usage(HostingServer $server, string $userName): HostingUsage;

    /** cPanel's `EmailAuth` checks (HO-79): the address the server sends the domain's email from and its public signing key. Changes nothing in the DNS. */
    public function mail(HostingServer $server, string $userName, string $domain): HostedMail;

    /** WHM `listpkgs` (HO-41): refused when the server has no such package. */
    public function packageLimits(HostingServer $server, string $package): PackageLimits;

    /** WHM `changepackage`. As with create(), find() decides whether it worked (HO-43). */
    public function changePackage(HostingServer $server, string $userName, string $package): void;

    /** WHM `suspendacct`: the site and mailboxes stop, nothing is deleted. As with create(), find() decides whether it worked (HO-50). */
    public function suspend(HostingServer $server, string $userName, string $reason): void;

    /** WHM `unsuspendacct` (HO-52). As with create(), find() decides whether it worked. */
    public function unsuspend(HostingServer $server, string $userName): void;

    /** WHM `start_autossl_check_for_one_user` (HO-20): asks the server to get a certificate for the account's names. */
    public function startCertificateCheck(HostingServer $server, string $userName): void;

    /** WHM `create_user_session` for cpaneld: a one-time link, unchecked (HO-17). */
    public function openLink(HostingServer $server, string $userName, HostingApp $app): string;
}
