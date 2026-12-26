<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Whm;

use PaxofiCloud\Application\Contracts\HostingServerReader;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;

/** How full a real WHM server is and which packages it offers (THREAT-MODEL-HOSTING.md HO-3, HO-76). */
final readonly class WhmServerReader implements HostingServerReader
{
    public function __construct(private WhmClient $client)
    {
    }

    public function read(HostingServer $server): ServerReading
    {
        $accounts = count(WhmValue::rows($this->client->call($server, 'listaccts', ['want' => 'user']), 'acct'));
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
            return new ServerReading($accounts, $this->diskPercent($server), $packages);
        } catch (\InvalidArgumentException) {
            throw WhmValue::bad();
        }
    }

    /** The fuller of the system disk and the disks that hold accounts; both must have room. */
    private function diskPercent(HostingServer $server): int
    {
        $fullest = null;
        foreach (WhmValue::rows($this->client->call($server, 'getdiskusage'), 'partition') as $row) {
            $mount = WhmValue::text($row, 'mount');
            if ($mount === '/' || preg_match('#^/home[0-9]*$#D', $mount) === 1) {
                $fullest = max($fullest ?? 0, WhmValue::number($row, 'percentage'));
            }
        }

        return $fullest ?? throw WhmValue::bad();
    }
}
