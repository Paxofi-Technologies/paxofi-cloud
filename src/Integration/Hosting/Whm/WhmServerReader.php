<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Whm;

use PaxofiCloud\Application\Contracts\HostingServerReader;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;

/**
 * How full a real WHM server is and which packages it offers (THREAT-MODEL-HOSTING.md HO-3, HO-76).
 * WHM answers `getdiskusage` for root only, and our token is a reseller's (HO-5), so the disk
 * figure is the reseller's accounts' own use against the space staff set for them.
 */
final readonly class WhmServerReader implements HostingServerReader
{
    public function __construct(private WhmClient $client)
    {
    }

    private const int BYTES_PER_MIB = 1_048_576;
    private const int BYTES_PER_GB = 1_000_000_000;

    public function read(HostingServer $server): ServerReading
    {
        if ($server->diskGb === null || $server->diskGb < 1) {
            throw new HostingServerUnreadable(HostingServerUnreadable::NO_DISK_SIZE);
        }
        $usedMib = 0;
        $rows = WhmValue::rows($this->client->call($server, 'listaccts', ['want' => 'user,diskused']), 'acct');
        foreach ($rows as $row) {
            $usedMib += WhmValue::number($row, 'diskused', 'M');
        }
        $accounts = count($rows);
        $packages = [];
        foreach (WhmValue::rows($this->client->call($server, 'listpkgs', ['want' => 'creatable']), 'pkg') as $row) {
            $name = WhmValue::text($row, 'name');
            // A package with a name we never sell does not make the server unreadable.
            if (ServerReading::isPackage($name)) {
                $packages[] = $name;
            }
        }
        sort($packages, SORT_STRING);
        try {
            return new ServerReading($accounts, self::diskPercent($usedMib, $server->diskGb), $packages);
        } catch (\InvalidArgumentException) {
            throw WhmValue::bad();
        }
    }

    /** The accounts' use as a share of their space, rounded up; a server over its space reads as full. */
    private static function diskPercent(int $usedMib, int $diskGb): int
    {
        return min(100, (int) ceil($usedMib * self::BYTES_PER_MIB * 100 / ($diskGb * self::BYTES_PER_GB)));
    }
}
