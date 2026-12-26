<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Dns;

use PaxofiCloud\Application\Contracts\HostingDomainProofReader;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;

/**
 * Reads the TXT record from two public resolvers (THREAT-MODEL-HOSTING.md
 * HO-8, HO-29). Both must show the value, and only an exact match of our own
 * value counts; nothing in the answers is kept.
 */
final readonly class PublicDnsProofReader implements HostingDomainProofReader
{
    private PublicDnsQuery $dns;

    /** @param \Closure(ProviderEndpoint): ProviderTransport|null $transportFor tests inject a fake */
    public function __construct(?\Closure $transportFor = null)
    {
        $this->dns = new PublicDnsQuery($transportFor);
    }

    public function shows(string $recordName, string $value): ?bool
    {
        $unknown = false;
        foreach (array_keys(PublicDnsQuery::RESOLVERS) as $resolver) {
            $found = $this->dns->ask($resolver, $recordName, 'TXT');
            // One resolver puts the text in quotes, the other does not.
            if ($found !== null && !in_array($value, array_map(static fn (string $text): string => trim($text, '"'), $found), true)) {
                return false;
            }
            $unknown = $unknown || $found === null;
        }

        return $unknown ? null : true;
    }
}
