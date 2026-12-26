<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Simulated;

use PaxofiCloud\Application\Contracts\HostingServerReader;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;

/**
 * The staging hosting server (THREAT-MODEL-HOSTING.md HO-6): answers without
 * calling anything. A host name starting with simulate-down never answers and
 * one starting with simulate-full is nearly full, so both can be tried.
 */
final readonly class SimulatedHostingServers implements HostingServerReader
{
    public const string DOWN = 'simulate-down';
    public const string FULL = 'simulate-full';
    public const array PACKAGES = ['cloud_start', 'cloud_grow', 'cloud_business', 'cloud_max', 'paxofi_starter', 'paxofi_business', 'paxofi_pro'];

    /** @param (\Closure(HostingServer): int)|null $accounts how many simulated accounts are on the server */
    public function __construct(string $appEnv, private ?\Closure $accounts = null)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('The simulated hosting server is never used in production.');
        }
    }

    public function read(HostingServer $server): ServerReading
    {
        if (str_starts_with($server->hostName, self::DOWN)) {
            throw new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
        }

        return new ServerReading($this->accounts === null ? 0 : ($this->accounts)($server), str_starts_with($server->hostName, self::FULL) ? 97 : 12, self::PACKAGES);
    }
}
