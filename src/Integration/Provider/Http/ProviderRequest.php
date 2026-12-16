<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Provider\Http;

use PaxofiCloud\Domain\Providers\ProviderConnection;

/**
 * An outbound provider API call relative to the adapter's fixed base URL.
 * Paths are built by adapters from validated values only; a path can never
 * carry a scheme, host, query string or traversal (SEC-012).
 *
 * A POST may carry a JSON body or a form body, never both. A form body can
 * hold credentials (Namecheap takes them as form fields, NC-3), so it is
 * redacted from debug output and a request can never be serialised.
 */
final class ProviderRequest
{
    private const array METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];
    /**
     * Extra request headers an adapter may set, each with the exact format
     * its value must have; anything else is refused. `__reseller` carries the
     * DomainNameAPI Reseller ID (DR-3); `X-Request-ID` and `X-Signature` sign
     * Dynadot calls (THREAT-MODEL-DOMAIN-PRICING.md DY-3); `X-API-Key` is the
     * Spaceship key, sent beside the secret in the endpoint's credential
     * header (SP-2); `username` is the go54 reseller account email, sent beside
     * the hourly token in the endpoint's credential header (GO-2). Header
     * values are sensitive and never shown in debug output.
     */
    private const array HEADERS = [
        'Idempotency-Key' => '/^[A-Za-z0-9._:-]{1,128}$/',
        '__reseller' => '/^[A-Za-z0-9._:-]{1,128}$/',
        'X-Request-ID' => '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
        'X-Signature' => '/^[A-Za-z0-9+\/]{43}=$/',
        'X-API-Key' => '/^[\x21-\x7E]{8,256}$/',
        'username' => ProviderConnection::GO54_USERNAME_FORMAT,
    ];

    /**
     * @param array<string, string|int> $query
     * @param array<array-key, mixed>|null $json
     * @param array<string, string> $headers
     * @param array<string, string>|null $form
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly ?array $json = null,
        #[\SensitiveParameter] public readonly array $headers = [],
        #[\SensitiveParameter] public readonly ?array $form = null,
    ) {
        foreach ($headers as $name => $value) {
            if (!isset(self::HEADERS[$name]) || preg_match(self::HEADERS[$name], $value) !== 1) {
                throw new \InvalidArgumentException('Provider request header is not allowed or has an invalid value.');
            }
        }
        if (!in_array($method, self::METHODS, true)) {
            throw new \InvalidArgumentException('Unsupported HTTP method for provider calls.');
        }
        // Segments are plain words (letters, digits, _ and -; Paystack references are upper-case), optionally dotted ("xml.response"); a segment never starts with a dot.
        if (preg_match('#^(/[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*)+$#', $path) !== 1) {
            throw new \InvalidArgumentException('Provider request path must be a plain relative path.');
        }
        if (($json !== null || $form !== null) && ($method === 'GET' || $method === 'HEAD' || $method === 'DELETE')) {
            throw new \InvalidArgumentException('GET and DELETE provider requests must not carry a body.');
        }
        if ($form !== null) {
            if ($json !== null || $form === []) {
                throw new \InvalidArgumentException('A provider request carries a JSON body or a non-empty form body, not both.');
            }
            foreach ($form as $name => $value) {
                // Plain names, or up to two plain bracket segments for nested forms (go54, PV-24).
                if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}(?:\[[A-Za-z0-9_]{1,32}\]){0,2}$/', (string) $name) !== 1
                    || strlen($value) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                    throw new \InvalidArgumentException('Provider form fields must be plain names with short single-line values.');
                }
            }
        }
    }

    /** @param array<string, string> $form */
    public static function postForm(string $path, #[\SensitiveParameter] array $form): self
    {
        return new self('POST', $path, [], null, [], $form);
    }

    /**
     * The exact bytes a JSON body is sent as. The HTTP client sends this and
     * nothing else, so an adapter that signs the body (Dynadot, PV-86) signs
     * what goes out.
     */
    public function encodedJson(): ?string
    {
        return $this->json === null ? null : json_encode($this->json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'method' => $this->method,
            'path' => $this->path,
            'query' => $this->query,
            'json' => $this->json === null ? null : '[omitted]',
            'headers' => array_keys($this->headers),
            'form' => $this->form === null ? null : array_fill_keys(array_keys($this->form), '[redacted]'),
        ];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Provider requests must not be serialised.');
    }

    /** @param array<string, string|int> $query */
    public static function get(string $path, array $query = []): self
    {
        return new self('GET', $path, $query);
    }

    /** Status and headers only; the response body is never read (RDAP existence checks). */
    public static function head(string $path): self
    {
        return new self('HEAD', $path);
    }

    /**
     * @param array<string, mixed> $json
     * @param array<string, string> $headers
     */
    public static function post(string $path, array $json, #[\SensitiveParameter] array $headers = []): self
    {
        return new self('POST', $path, [], $json, $headers);
    }

    /**
     * A partial update with a JSON body (the PowerDNS record set API, ADR-003).
     *
     * @param array<string, mixed> $json
     */
    public static function patch(string $path, array $json): self
    {
        return new self('PATCH', $path, [], $json);
    }

    public static function delete(string $path): self
    {
        return new self('DELETE', $path);
    }
}
