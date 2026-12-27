<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Whm;

use PaxofiCloud\Application\Contracts\HostingRemovals;
use PaxofiCloud\Application\Hosting\FoundHostingAccount;
use PaxofiCloud\Domain\Hosting\HostingServer;

/** Deleting accounts on a cPanel server (THREAT-MODEL-HOSTING.md HO-86 to HO-89), through the client that holds the token for it. */
final readonly class WhmHostingRemovals implements HostingRemovals
{
    public function __construct(private WhmRemovalClient $client)
    {
    }

    public function simulated(): bool
    {
        return false;
    }

    public function find(HostingServer $server, string $userName): ?FoundHostingAccount
    {
        return WhmAccount::found(WhmAccount::row($this->client->call($server, 'listaccts', WhmAccount::search($userName)), $userName));
    }

    public function backups(HostingServer $server): array
    {
        $data = $this->client->call($server, 'backup_set_list_combined');
        $sets = $data['backup_set'] ?? null;
        $legend = $data['destination_legend'] ?? [];
        if (!is_array($sets) || !is_array($legend)) {
            throw WhmValue::bad();
        }
        // HO-87: a backup on the server itself is gone with the server. Its own disk is called "local", and a destination can be local too.
        $elsewhere = [];
        foreach ($legend as $id => $destination) {
            $type = is_array($destination) ? ($destination['type'] ?? null) : null;
            if (is_string($type) && $type !== '' && strtolower($type) !== 'local') {
                $elsewhere[(string) $id] = true;
            }
        }
        $newest = [];
        foreach ($sets as $user => $rows) {
            foreach (is_array($rows) ? $rows : throw WhmValue::bad() as $row) {
                $when = is_array($row) ? ($row['when'] ?? null) : null;
                $where = is_array($row) ? ($row['where'] ?? null) : null;
                if (!is_string($when) || !is_string($where) || preg_match('/^(\d{4})-(\d{2})-(\d{2})(T|$)/D', $when, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    throw WhmValue::bad();
                }
                $day = new \DateTimeImmutable(substr($when, 0, 10), new \DateTimeZone('UTC'));
                if ($where !== 'local' && isset($elsewhere[$where]) && $day > ($newest[(string) $user] ?? null)) {
                    $newest[(string) $user] = $day;
                }
            }
        }

        return $newest;
    }

    public function remove(HostingServer $server, string $userName): void
    {
        // The server's own copy of the zone goes too, or the domain could not be added here again; the zone the world reads is on our name servers (HO-91).
        $this->client->call($server, 'removeacct', ['username' => WhmAccount::user($userName), 'keepdns' => 0]);
    }
}
