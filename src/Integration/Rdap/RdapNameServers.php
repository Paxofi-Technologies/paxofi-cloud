<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Rdap;

use PaxofiCloud\Application\Contracts\RdapDirectory;
use PaxofiCloud\Application\Contracts\RegistryNameServers;
use PaxofiCloud\Application\Domains\Dns\Cleanup\RegistryDelegation;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderHttpClient;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;

/**
 * The name servers a registry lists for a domain, from its RDAP record
 * (THREAT-MODEL-PROVISIONING PV-349). The same transport rules as the RDAP
 * search check (one allow-listed server, own DNS, public-IP pinning, verified
 * TLS, no redirects, 64 KiB at most). Only `nameservers[].ldhName` is read;
 * 404 means not registered; anything else, or anything malformed, is unknown.
 */
final readonly class RdapNameServers implements RegistryNameServers
{
    public const int MAX_BYTES = 65_536;
    /** More than any registry allows; a longer list is malformed. */
    public const int MAX_HOSTS = 13;
    private const string HOST = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D';

    /** @param \Closure(ProviderEndpoint): ProviderTransport|null $transportFor tests inject a fake */
    public function __construct(private RdapDirectory $directory, private ?\Closure $transportFor = null)
    {
    }

    public function delegation(string $domain): RegistryDelegation
    {
        $dot = strpos($domain, '.');
        $server = $dot === false ? null : $this->directory->serverFor(substr($domain, $dot + 1));
        if ($server === null) {
            return RegistryDelegation::unknown();
        }
        try {
            $endpoint = new ProviderEndpoint($server, 'X-Client', '', 'application/rdap+json');
            $transport = $this->transportFor !== null
                ? ($this->transportFor)($endpoint)
                : new ProviderHttpClient([$endpoint], connectTimeoutMs: 2_000, totalTimeoutMs: 5_000, maxResponseBytes: self::MAX_BYTES);
            $response = $transport->send($server, ProviderRequest::get('/domain/' . $domain), new ProviderCredential('rdap-client-tag', 'paxoficloud'));
        } catch (\Throwable) {
            return RegistryDelegation::unknown();
        }
        if ($response->status === 404) {
            return RegistryDelegation::notRegistered();
        }
        if ($response->status !== 200 || strlen($response->body) > self::MAX_BYTES) {
            return RegistryDelegation::unknown();
        }

        return self::read($domain, $response->body);
    }

    /** The reply must name the domain and list its name servers as host names; otherwise unknown. */
    public static function read(string $domain, string $body): RegistryDelegation
    {
        try {
            $json = ExactJson::decode($body, 32);
        } catch (\Throwable) {
            return RegistryDelegation::unknown();
        }
        $name = $json['ldhName'] ?? null;
        if (!is_string($name) || strtolower(rtrim($name, '.')) !== $domain) {
            return RegistryDelegation::unknown();
        }
        $list = $json['nameservers'] ?? [];
        if (!is_array($list) || !array_is_list($list) || count($list) > self::MAX_HOSTS) {
            return RegistryDelegation::unknown();
        }
        $hosts = [];
        foreach ($list as $entry) {
            $host = is_array($entry) ? ($entry['ldhName'] ?? null) : null;
            if (!is_string($host)) {
                return RegistryDelegation::unknown();
            }
            $host = strtolower(rtrim($host, '.'));
            if (preg_match(self::HOST, $host) !== 1) {
                return RegistryDelegation::unknown();
            }
            $hosts[$host] = true;
        }

        return RegistryDelegation::delegated(array_keys($hosts));
    }
}
