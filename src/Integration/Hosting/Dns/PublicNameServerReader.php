<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Dns;

use PaxofiCloud\Application\Contracts\PublicNameServers;
use PaxofiCloud\Application\Domains\Dns\OurNameServers;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;

/** Asks two public resolvers for a domain's name servers (THREAT-MODEL-PROVISIONING.md PV-408). Only whether one is ours is kept. */
final readonly class PublicNameServerReader implements PublicNameServers
{
    private PublicDnsQuery $dns;

    /** @param \Closure(ProviderEndpoint): ProviderTransport|null $transportFor tests inject a fake */
    public function __construct(?\Closure $transportFor = null)
    {
        $this->dns = new PublicDnsQuery($transportFor);
    }

    public function usesOurs(string $domain): ?bool
    {
        $unknown = false;
        foreach (array_keys(PublicDnsQuery::RESOLVERS) as $resolver) {
            $hosts = $this->dns->ask($resolver, $domain, 'NS');
            if ($hosts !== null && OurNameServers::anyIn(array_map(static fn (string $host): string => strtolower(rtrim($host, '.')), $hosts))) {
                return true;
            }
            $unknown = $unknown || $hosts === null;
        }

        return $unknown ? null : false;
    }
}
