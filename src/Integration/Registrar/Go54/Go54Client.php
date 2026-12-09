<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RegistrarApiProbe;
use PaxofiCloud\Application\Registrar\ApiProbeResult;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\ResponseShape;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Integration\Provider\ProviderCredentialSource;

/**
 * go54 (formerly Whogohost) adapter (THREAT-MODEL-DOMAIN-PRICING.md §9). Our
 * own client over ProviderHttpClient, no vendor library (GO-1). The hourly
 * token goes in the endpoint's `token` header and the account email in
 * `username`; the API key is never sent (GO-2).
 *
 * Today it makes only the read-only API check (GO-10): fixed read calls whose
 * replies are reduced to status, outcome, content family, size and a
 * value-free shape. No value from a reply is kept or returned.
 */
final readonly class Go54Client implements RegistrarApiProbe
{
    public const string PROVIDER = 'go54';
    public const string BASE_URL = 'https://whogohost.com/host/modules/addons/DomainsReseller/api/index.php';
    public const int MAX_RESPONSE_BYTES = 2_097_152;

    public function __construct(
        private ProviderTransport $transport,
        private ProviderCredentialSource $credentials,
        private string $credentialId,
        private RegistrarWriteGuard $guard,
        private Clock $clock,
    ) {
    }

    public static function endpoint(): ProviderEndpoint
    {
        return new ProviderEndpoint(self::BASE_URL, 'token', '');
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function operations(): array
    {
        return array_map(static fn (Go54Operation $o): string => $o->value, Go54Operation::cases());
    }

    public function probe(string $operation): ApiProbeResult
    {
        $op = Go54Operation::from($operation);
        [$method, $path, $action] = $op->spec();
        $this->guard->check($action, self::PROVIDER);
        try {
            $stored = $this->credentials->load($this->credentialId);
        } catch (\RuntimeException) {
            throw new RegistrarUnavailable('credential_missing');
        }
        $headers = Go54Credential::from($stored)->headers($this->clock->now());

        try {
            $response = $this->transport->send(
                self::BASE_URL,
                new ProviderRequest($method, $path, [], null, ['username' => $headers['username']], $op->form()),
                new ProviderCredential($this->credentialId, $headers['token']),
            );
        } catch (TransportFailure) {
            return new ApiProbeResult($op->value, 0, 'transport', 'none', 0, null);
        }

        return self::result($op, $response);
    }

    private static function result(Go54Operation $op, ProviderResponse $response): ApiProbeResult
    {
        $shape = ResponseShape::of($response->body);
        $status = $response->status;
        $outcome = match (true) {
            $status >= 200 && $status <= 299 => $shape === null ? 'not_json' : 'ok',
            $status === 401 || $status === 403 => 'unauthorised',
            $status === 404 => 'not_found',
            $status === 405 => 'method_not_allowed',
            $status === 429 => 'rate_limited',
            default => 'provider_error',
        };

        return new ApiProbeResult($op->value, max(0, min(599, $status)), $outcome, self::content($response->header('content-type')), strlen($response->body), $shape);
    }

    private static function content(?string $type): string
    {
        $type = strtolower(trim(explode(';', $type ?? '')[0]));

        return match (true) {
            $type === '' => 'none',
            str_contains($type, 'json') => 'json',
            $type === 'text/html' => 'html',
            str_contains($type, 'xml') => 'xml',
            str_starts_with($type, 'text/') => 'text',
            default => 'other',
        };
    }
}
