<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Cleanup;

use PaxofiCloud\Application\Domains\Dns\OurNameServers;

/**
 * Host names under our own domains (PV-352). A customer record that sends traffic
 * to one of them that is not a live service could be taken over if we ever give
 * that name to someone else, so it is flagged.
 */
final readonly class PaxofiHosts
{
    public const array SUFFIXES = ['paxoficloud.com', 'paxofi.com', 'paxofi.cloud'];
    /** Live names that are always ours, besides the name servers and the app's own host. */
    public const array LIVE = ['paxoficloud.com', 'www.paxoficloud.com', 'paxofi.com', 'www.paxofi.com'];

    /** @var array<string, true> */
    private array $live;

    /** @param list<string> $extraLive further live host names, for example the app host from APP_URL */
    public function __construct(array $extraLive = [])
    {
        $live = [];
        foreach ([...self::LIVE, ...OurNameServers::HOSTS, ...$extraLive] as $host) {
            $live[strtolower(rtrim($host, '.'))] = true;
        }
        $this->live = $live;
    }

    public static function ours(string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));
        foreach (self::SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return true;
            }
        }

        return false;
    }

    /** True for one of our host names that is not a live service. */
    public function unused(string $host): bool
    {
        return self::ours($host) && !isset($this->live[strtolower(rtrim($host, '.'))]);
    }
}
