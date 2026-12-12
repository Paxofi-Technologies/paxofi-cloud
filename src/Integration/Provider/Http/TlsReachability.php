<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Provider\Http;

use PaxofiCloud\Application\Contracts\ServiceReachability;
use PaxofiCloud\Application\Monitoring\ReachResult;

/**
 * Check now (THREAT-MODEL-SERVICE-STATUS.md SS-7, SS-T3): resolves the fixed
 * host ourselves, refuses it if any address is non-public (the
 * ProviderHttpClient rules), connects to port 443 and completes a TLS 1.2+
 * handshake that verifies the certificate for that host. Nothing is written
 * on the connection, so no request and no credential is ever sent.
 */
final readonly class TlsReachability implements ServiceReachability
{
    public function __construct(
        private HostResolver $resolver = new SystemHostResolver(),
        private float $connectTimeoutSeconds = 3.0,
        private int $handshakeTimeoutSeconds = 4,
    ) {
    }

    public function reach(string $host): ReachResult
    {
        $start = hrtime(true);
        $ms = static fn (): int => (int) ((hrtime(true) - $start) / 1_000_000);
        $addresses = $this->resolver->resolve($host);
        if ($addresses === []) {
            return new ReachResult(false, 'dns', $ms());
        }
        foreach ($addresses as $ip) {
            if (!ProviderHttpClient::isPublicAddress($ip)) {
                return new ReachResult(false, 'non_public', $ms());
            }
        }
        $ip = $addresses[0];
        $target = sprintf(str_contains($ip, ':') ? 'tcp://[%s]:443' : 'tcp://%s:443', $ip);
        $context = stream_context_create(['ssl' => [
            'peer_name' => $host,
            'SNI_enabled' => true,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'disable_compression' => true,
        ]]);
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client($target, $errno, $errstr, $this->connectTimeoutSeconds, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            return new ReachResult(false, 'connect', $ms());
        }
        try {
            stream_set_timeout($stream, $this->handshakeTimeoutSeconds);
            $ok = @stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
        } finally {
            fclose($stream);
        }

        return $ok === true ? new ReachResult(true, null, $ms()) : new ReachResult(false, 'tls', $ms());
    }
}
