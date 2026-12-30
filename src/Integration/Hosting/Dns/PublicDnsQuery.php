<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Dns;

use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderHttpClient;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * One question to a public resolver over HTTPS (THREAT-MODEL-HOSTING.md
 * HO-29). Plain DNS can be forged on the way; these answers come over
 * verified TLS. Answers are untrusted: the caller checks every value.
 */
final readonly class PublicDnsQuery
{
    public const array RESOLVERS = ['https://cloudflare-dns.com' => '/dns-query', 'https://dns.google' => '/resolve'];
    public const array TYPES = ['A' => 1, 'NS' => 2, 'TXT' => 16, 'AAAA' => 28];
    private const int MAX_BYTES = 65_536;
    private const int NAME_ERROR = 3;

    /** @param \Closure(ProviderEndpoint): ProviderTransport|null $transportFor tests inject a fake */
    public function __construct(private ?\Closure $transportFor = null)
    {
    }

    /**
     * @param key-of<self::RESOLVERS> $resolver
     * @param key-of<self::TYPES> $type
     * @return list<string>|null the values of this type, empty when there are none; null when it did not answer
     */
    public function ask(string $resolver, string $name, string $type): ?array
    {
        try {
            $endpoint = new ProviderEndpoint($resolver, 'X-Client', '', 'application/dns-json');
            $transport = $this->transportFor !== null
                ? ($this->transportFor)($endpoint)
                : new ProviderHttpClient([$endpoint], connectTimeoutMs: 2_000, totalTimeoutMs: 4_000, maxResponseBytes: self::MAX_BYTES);
            $response = $transport->send($resolver, ProviderRequest::get(self::RESOLVERS[$resolver], ['name' => $name, 'type' => $type]), new ProviderCredential('dns-client-tag', 'paxoficloud'));
            $data = $response->status === 200 ? json_decode($response->body, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (\Throwable) {
            return null;
        }
        $status = is_array($data) ? ($data['Status'] ?? null) : null;
        if (!is_array($data) || ($status !== 0 && $status !== self::NAME_ERROR)) {
            return null;
        }
        $values = [];
        foreach (is_array($data['Answer'] ?? null) ? $data['Answer'] : [] as $record) {
            if (is_array($record) && ($record['type'] ?? null) === self::TYPES[$type] && is_string($record['data'] ?? null)) {
                $values[] = $record['data'];
            }
        }

        return $values;
    }
}
