<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting;

use PaxofiCloud\Application\Contracts\HostingSiteProbe;
use PaxofiCloud\Domain\Hosting\SiteCertificate;
use PaxofiCloud\Integration\Hosting\Dns\PublicDnsQuery;
use PaxofiCloud\Integration\Provider\Http\ProviderHttpClient;

/**
 * Looks at a hosted domain from outside (THREAT-MODEL-HOSTING.md HO-20,
 * HO-21, HO-37). The addresses come from public DNS over HTTPS. The
 * certificate comes from a TLS handshake on port 443 of our own server that
 * verifies the name; nothing is written on the connection.
 */
final readonly class PublicSiteProbe implements HostingSiteProbe
{
    public function __construct(
        private PublicDnsQuery $dns = new PublicDnsQuery(),
        private float $connectTimeoutSeconds = 3.0,
        private int $handshakeTimeoutSeconds = 4,
    ) {
    }

    public function addresses(string $domain): ?array
    {
        foreach (array_keys(PublicDnsQuery::RESOLVERS) as $resolver) {
            $four = $this->dns->ask($resolver, $domain, 'A');
            $six = $four === null ? null : $this->dns->ask($resolver, $domain, 'AAAA');
            if ($four !== null && $six !== null) {
                return array_values(array_unique(array_filter([...$four, ...$six], static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false)));
            }
        }

        return null;
    }

    public function certificate(string $domain, string $address): SiteCertificate
    {
        if (!ProviderHttpClient::isPublicAddress($address)) {
            return SiteCertificate::unreachable();
        }
        $context = stream_context_create(['ssl' => [
            'peer_name' => $domain,
            'SNI_enabled' => true,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'disable_compression' => true,
            'capture_peer_cert' => true,
        ]]);
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(sprintf('tcp://%s:443', $address), $errno, $errstr, $this->connectTimeoutSeconds, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            return SiteCertificate::unreachable();
        }
        try {
            stream_set_timeout($stream, $this->handshakeTimeoutSeconds);
            if (@stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                return SiteCertificate::notValid();
            }
            $ssl = stream_context_get_params($stream)['options']['ssl'] ?? null;
        } finally {
            fclose($stream);
        }
        $certificate = is_array($ssl) ? ($ssl['peer_certificate'] ?? null) : null;

        return self::describe($certificate instanceof \OpenSSLCertificate ? openssl_x509_parse($certificate) : false);
    }

    /** @param array<array-key, mixed>|false $certificate a certificate the handshake has verified, as openssl_x509_parse() returns it */
    public static function describe(array|false $certificate): SiteCertificate
    {
        $until = $certificate === false ? null : ($certificate['validTo_time_t'] ?? null);
        if ($certificate === false || !is_int($until)) {
            return SiteCertificate::notValid();
        }
        $issuer = is_array($certificate['issuer'] ?? null) ? ($certificate['issuer']['O'] ?? null) : null;

        return SiteCertificate::valid(is_string($issuer) ? $issuer : null, (new \DateTimeImmutable('@' . $until))->setTimezone(new \DateTimeZone('UTC')));
    }
}
