<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingServerPaused;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Hosting\HostingApp;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\HostingUsage;
use PaxofiCloud\Domain\Hosting\PackageLimits;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/** One breaker per hosting server, so a server that is down stops only its own calls (THREAT-MODEL-HOSTING.md HO-11, H-09). */
final readonly class CircuitBreakingHostingAccounts implements HostingAccounts
{
    public function __construct(private HostingAccounts $accounts, private ProviderCircuit $circuit)
    {
    }

    /** At most 32 characters, the breaker's limit. */
    public static function key(HostingServer $server): string
    {
        return 'hosting-' . substr($server->id, 0, 24);
    }

    public function simulated(): bool
    {
        return $this->accounts->simulated();
    }

    public function userNameIsFree(HostingServer $server, string $userName): bool
    {
        return $this->call($server, fn (): bool => $this->accounts->userNameIsFree($server, $userName));
    }

    public function find(HostingServer $server, string $userName): ?FoundHostingAccount
    {
        return $this->call($server, fn (): ?FoundHostingAccount => $this->accounts->find($server, $userName));
    }

    public function create(HostingServer $server, NewHostingAccount $account): void
    {
        $this->call($server, function () use ($server, $account): null {
            $this->accounts->create($server, $account);

            return null;
        });
    }

    public function usage(HostingServer $server, string $userName): HostingUsage
    {
        return $this->call($server, fn (): HostingUsage => $this->accounts->usage($server, $userName));
    }

    public function mail(HostingServer $server, string $userName, string $domain): HostedMail
    {
        return $this->call($server, fn (): HostedMail => $this->accounts->mail($server, $userName, $domain));
    }

    public function packageLimits(HostingServer $server, string $package): PackageLimits
    {
        return $this->call($server, fn (): PackageLimits => $this->accounts->packageLimits($server, $package));
    }

    public function changePackage(HostingServer $server, string $userName, string $package): void
    {
        $this->call($server, function () use ($server, $userName, $package): null {
            $this->accounts->changePackage($server, $userName, $package);

            return null;
        });
    }

    public function suspend(HostingServer $server, string $userName, string $reason): void
    {
        $this->call($server, function () use ($server, $userName, $reason): null {
            $this->accounts->suspend($server, $userName, $reason);

            return null;
        });
    }

    public function unsuspend(HostingServer $server, string $userName): void
    {
        $this->call($server, function () use ($server, $userName): null {
            $this->accounts->unsuspend($server, $userName);

            return null;
        });
    }

    public function startCertificateCheck(HostingServer $server, string $userName): void
    {
        $this->call($server, function () use ($server, $userName): null {
            $this->accounts->startCertificateCheck($server, $userName);

            return null;
        });
    }

    public function openLink(HostingServer $server, string $userName, HostingApp $app): string
    {
        return $this->call($server, fn (): string => $this->accounts->openLink($server, $userName, $app));
    }

    /**
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    private function call(HostingServer $server, \Closure $call): mixed
    {
        $key = self::key($server);
        $wait = $this->circuit->wait($key);
        if ($wait > 0) {
            throw new HostingServerPaused($wait);
        }
        try {
            $answer = $call();
        } catch (HostingServerUnreadable $e) {
            $this->circuit->record($key, match ($e->reason) {
                // The server answered; only its answer was no.
                HostingServerUnreadable::REFUSED => JobOutcome::needsStaff('server_refused'),
                HostingServerUnreadable::BAD_ANSWER => JobOutcome::retry('reply_unreadable'),
                default => JobOutcome::retry('transport'),
            });
            throw $e;
        } catch (\Throwable $e) {
            $this->circuit->record($key, null);
            throw $e;
        }
        $this->circuit->record($key, JobOutcome::succeeded());

        return $answer;
    }
}
