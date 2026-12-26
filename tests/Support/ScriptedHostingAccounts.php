<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Hosting\FoundHostingAccount;
use PaxofiCloud\Application\Hosting\NewHostingAccount;
use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Hosting\HostingApp;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\HostingUsage;
use PaxofiCloud\Domain\Hosting\PackageLimits;

/** A hosting server that keeps accounts in memory and fails when told to. */
final class ScriptedHostingAccounts implements HostingAccounts
{
    /** @var array<string, FoundHostingAccount> by user name */
    public array $accounts = [];
    /** @var list<string> */
    public array $calls = [];
    /** @var list<NewHostingAccount> */
    public array $created = [];
    /** @var array<string, list<HostingServerUnreadable|null>> call => what each next one does */
    public array $faults = [];
    /** True: the account is made before create() fails (a lost answer). */
    public bool $createsAnyway = false;
    public string $link = 'https://web1.hosting.test:2083/cpsess1234567890/login/?session=abc';
    public int $takenNames = 0;
    /** Null: the server names something outside the bounds. */
    public ?HostingUsage $usage = null;
    /** Null: the server refuses to say. */
    public ?HostedMail $mail = null;
    /** @var array<string, PackageLimits> by package */
    public array $packages = [];
    /** True: the package is changed before changePackage() fails (a lost answer). */
    public bool $changesAnyway = false;

    public function simulated(): bool
    {
        return true;
    }

    public function userNameIsFree(HostingServer $server, string $userName): bool
    {
        $this->calling('name');

        return $this->takenNames-- <= 0;
    }

    public function find(HostingServer $server, string $userName): ?FoundHostingAccount
    {
        $this->calling('find');

        return $this->accounts[$userName] ?? null;
    }

    public function create(HostingServer $server, NewHostingAccount $account): void
    {
        $this->created[] = $account;
        if ($this->createsAnyway) {
            $this->accounts[$account->userName] = new FoundHostingAccount($account->domain, $account->package);
        }
        $this->calling('create');
        $this->accounts[$account->userName] = new FoundHostingAccount($account->domain, $account->package);
    }

    public function usage(HostingServer $server, string $userName): HostingUsage
    {
        $this->calling('usage:' . $userName);

        return $this->usage ?? throw new \InvalidArgumentException('out of range');
    }

    public function mail(HostingServer $server, string $userName, string $domain): HostedMail
    {
        $this->calling('mail:' . $domain);

        return $this->mail ?? throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
    }

    public function packageLimits(HostingServer $server, string $package): PackageLimits
    {
        $this->calling('limits:' . $package);

        return $this->packages[$package] ?? throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
    }

    public function changePackage(HostingServer $server, string $userName, string $package): void
    {
        $changed = new FoundHostingAccount(($this->accounts[$userName] ?? throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED))->domain, $package);
        if ($this->changesAnyway) {
            $this->accounts[$userName] = $changed;
        }
        $this->calling('change:' . $package);
        $this->accounts[$userName] = $changed;
    }

    public function suspend(HostingServer $server, string $userName, string $reason): void
    {
        $this->setReason('suspend', $userName, $reason);
    }

    public function unsuspend(HostingServer $server, string $userName): void
    {
        $this->setReason('unsuspend', $userName, null);
    }

    private function setReason(string $call, string $userName, ?string $reason): void
    {
        $account = $this->accounts[$userName] ?? throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        $changed = new FoundHostingAccount($account->domain, $account->package, $reason);
        if ($this->changesAnyway) {
            $this->accounts[$userName] = $changed;
        }
        $this->calling($call . ':' . $userName);
        $this->accounts[$userName] = $changed;
    }

    public function startCertificateCheck(HostingServer $server, string $userName): void
    {
        $this->calling('certificate:' . $userName);
    }

    public function openLink(HostingServer $server, string $userName, HostingApp $app): string
    {
        $this->calling('open:' . $userName . ':' . $app->value);

        return $this->link;
    }

    private function calling(string $call): void
    {
        $this->calls[] = $call;
        $key = explode(':', $call)[0];
        $fault = isset($this->faults[$key]) ? array_shift($this->faults[$key]) : null;
        if ($fault !== null) {
            throw $fault;
        }
    }
}
