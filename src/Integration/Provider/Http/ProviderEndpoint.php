<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Provider\Http;

/**
 * One allow-listed provider API base URL (SEC-012). Only https, a DNS
 * hostname (never an IP literal), the default port and a plain path prefix
 * are accepted, so a misconfigured base URL cannot point workers at an
 * internal address or a non-TLS endpoint.
 *
 * The endpoint also fixes how the credential is presented: most providers
 * take `Authorization: Bearer <token>`; some (Postmark) use their own header
 * with the raw token, i.e. authHeader "X-Postmark-Server-Token", scheme "".
 * The accepted media type defaults to JSON; Namecheap answers in XML.
 *
 * One kind of endpoint lives on our own private network: the PowerDNS API
 * (ADR-003 rule 5, domain management DM-17). It is marked privateNetwork, so
 * the client accepts only private addresses for it (and never public ones),
 * and it may name the CA file that signed its certificate. Every other rule
 * holds for it too: https, a DNS name, the default port.
 *
 * One other port is allowed, and only when named: 2087, where WHM answers
 * with the certificate cPanel keeps for the server's own name
 * (THREAT-MODEL-HOSTING.md HO-4). The port is a separate argument, never part
 * of the base URL, so a configured URL still cannot carry one.
 */
final class ProviderEndpoint
{
    public const int DEFAULT_PORT = 443;
    /** WHM's own https port (HO-4); the only port besides 443 that any endpoint may use. */
    public const int WHM_PORT = 2087;

    public readonly string $host;
    public readonly string $pathPrefix;

    public function __construct(
        public readonly string $baseUrl,
        public readonly string $authHeader = 'Authorization',
        public readonly string $authScheme = 'Bearer',
        public readonly string $accept = 'application/json',
        public readonly bool $privateNetwork = false,
        public readonly ?string $caFile = null,
        public readonly int $port = self::DEFAULT_PORT,
    ) {
        if ($port !== self::DEFAULT_PORT && $port !== self::WHM_PORT) {
            throw new \InvalidArgumentException('Provider port must be 443, or 2087 for WHM.');
        }
        if ($port !== self::DEFAULT_PORT && $privateNetwork) {
            throw new \InvalidArgumentException('A private-network endpoint uses the default port.');
        }
        if ($caFile !== null && (!$privateNetwork || preg_match('#^(/[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*)+\.(pem|crt)$#D', $caFile) !== 1)) {
            throw new \InvalidArgumentException('A CA file is only for a private-network endpoint and must be an absolute .pem or .crt path.');
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9-]{0,63}$/', $authHeader) !== 1 || preg_match('/^[A-Za-z]{0,16}$/', $authScheme) !== 1) {
            throw new \InvalidArgumentException('Provider auth header must be a plain header name and the scheme a plain word.');
        }
        if (preg_match('#^[a-z]+/[a-z0-9.+-]+$#', $accept) !== 1) {
            throw new \InvalidArgumentException('Provider accept type must be a plain media type.');
        }
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || !isset($parts['host'])) {
            throw new \InvalidArgumentException('Provider base URL must be an https URL with a host.');
        }
        if (isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('Provider base URL must not contain a port, credentials, query or fragment.');
        }
        $host = strtolower($parts['host']);
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
            || preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) !== 1) {
            throw new \InvalidArgumentException('Provider base URL host must be a public DNS name, not an IP address.');
        }
        $path = $parts['path'] ?? '';
        // Plain word segments, optionally dotted (go54's ".../DomainsReseller/api/index.php"); a segment never starts with a dot, so no traversal.
        if ($path !== '' && preg_match('#^(/[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*)+$#', $path) !== 1) {
            throw new \InvalidArgumentException('Provider base URL path must be a plain prefix such as /v1.');
        }

        $this->host = $host;
        $this->pathPrefix = $path;
    }

    /** The credential header line for this endpoint. */
    public function authorization(#[\SensitiveParameter] string $secret): string
    {
        return $this->authHeader . ': ' . ($this->authScheme === '' ? '' : $this->authScheme . ' ') . $secret;
    }

    /** @param array<string, string|int> $query */
    public function url(string $path, array $query): string
    {
        $url = 'https://' . $this->host . ($this->port === self::DEFAULT_PORT ? '' : ':' . $this->port) . $this->pathPrefix . $path;

        return $query === [] ? $url : $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
