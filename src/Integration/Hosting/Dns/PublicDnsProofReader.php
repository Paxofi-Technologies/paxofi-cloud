<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Dns;

use PaxofiCloud\Application\Contracts\HostingDomainProofReader;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderHttpClient;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * Reads the TXT record from two public resolvers over HTTPS
 * (THREAT-MODEL-HOSTING.md HO-8, HO-29). Plain DNS can be forged on the way;
 * these answers come over verified TLS, and both resolvers must show the
 * value. Answers are untrusted: only an exact match of our own value counts,
 * and nothing in them is kept.
 */
final readonly class PublicDnsProofReader implements HostingDomainProofReader
{
    public const array RESOLVERS = ['https://cloudflare-dns.com' => '/dns-query', 'https://dns.google' => '/resolve'];
    private const int MAX_BYTES = 65_536;
    private const int TYPE_TXT = 16;
    private const int NAME_ERROR = 3;

    /** @param \Closure(ProviderEndpoint): ProviderTransport|null $transportFor tests inject a fake */
    public function __construct(private ?\Closure $transportFor = null)
    {
    }

    public function shows(string $recordName, string $value): ?bool
    {
        $unknown = false;
        foreach (self::RESOLVERS as $base => $path) {
            $answer = $this->ask($base, $path, $recordName, $value);
            if ($answer === false) {
                return false;
            }
            $unknown = $unknown || $answer === null;
        }

        return $unknown ? null : true;
    }

    private function ask(string $base, string $path, string $name, string $value): ?bool
    {
        try {
            $endpoint = new ProviderEndpoint($base, 'X-Client', '', 'application/dns-json');
            $transport = $this->transportFor !== null
                ? ($this->transportFor)($endpoint)
                : new ProviderHttpClient([$endpoint], connectTimeoutMs: 2_000, totalTimeoutMs: 4_000, maxResponseBytes: self::MAX_BYTES);
            $response = $transport->send($base, ProviderRequest::get($path, ['name' => $name, 'type' => 'TXT']), new ProviderCredential('dns-client-tag', 'paxoficloud'));
            $data = $response->status === 200 ? json_decode($response->body, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (\Throwable) {
            return null;
        }
        $status = is_array($data) ? ($data['Status'] ?? null) : null;
        if (!is_array($data) || ($status !== 0 && $status !== self::NAME_ERROR)) {
            return null;
        }
        foreach (is_array($data['Answer'] ?? null) ? $data['Answer'] : [] as $record) {
            // One resolver puts the text in quotes, the other does not.
            if (is_array($record) && ($record['type'] ?? null) === self::TYPE_TXT && is_string($record['data'] ?? null) && trim($record['data'], '"') === $value) {
                return true;
            }
        }

        return false;
    }
}
