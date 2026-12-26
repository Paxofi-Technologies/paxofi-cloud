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
 * Accounts are added with the account creation call (build part 3).
 */
final readonly class SimulatedHostingServers implements HostingServerReader
{
    public const string DOWN = 'simulate-down';
    public const string FULL = 'simulate-full';
    public const array PACKAGES = ['paxofi_starter', 'paxofi_business', 'paxofi_pro'];

    public function __construct(string $appEnv)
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

        return new ServerReading(0, str_starts_with($server->hostName, self::FULL) ? 97 : 12, self::PACKAGES);
    }
}
