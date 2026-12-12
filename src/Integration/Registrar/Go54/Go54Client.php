<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DomainPriceFeed;
use PaxofiCloud\Application\Contracts\RegistrarApiProbe;
use PaxofiCloud\Application\Provisioning\Registration\DomainNames;
use PaxofiCloud\Application\Registrar\ApiProbeResult;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Registrar\FeedFieldInventory;
use PaxofiCloud\Domain\Registrar\SkippedTld;
use PaxofiCloud\Domain\Registrar\TldCostList;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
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
 * It makes the read-only API check (GO-10, GO-15): fixed read calls, the
 * lookup with a fixed made-up name among them, whose replies
 * are reduced to status, outcome, content family, size and a value-free
 * shape. And it is the go54 price feed (GO-11): one `GET /tlds/pricing`,
 * parsed strictly, naira items only.
 */
final readonly class Go54Client implements RegistrarApiProbe, DomainPriceFeed
{
    public const string PROVIDER = 'go54';
    /** GO-11: go54 has no test system; its snapshots are always from the live account. */
    public const string ENVIRONMENT = 'live';
    public const int MAX_ITEMS = 2000;
    public const string BASE_URL = 'https://whogohost.com/host/modules/addons/DomainsReseller/api/index.php';
    public const int MAX_RESPONSE_BYTES = 2_097_152;
    /** GO-15: the API check's lookup asks about this fixed made-up name only, never a customer's. */
    public const string PROBE_LABEL = 'paxofi-api-check';
    public const string PROBE_TLD = 'ng';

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
        return array_map(static fn (Go54Operation $o): string => $o->value, Go54Operation::probes());
    }

    public function probe(string $operation): ApiProbeResult
    {
        $op = Go54Operation::from($operation);
        if (!in_array($op, Go54Operation::probes(), true)) {
            throw new \InvalidArgumentException('Only the API check reads can be probed.');
        }
        try {
            $response = $this->send($op);
        } catch (TransportFailure) {
            return new ApiProbeResult($op->value, 0, 'transport', 'none', 0, null);
        }

        return self::result($op, $response);
    }

    public function fetchAll(): TldCostList
    {
        try {
            $response = $this->send(Go54Operation::TldPricing);
        } catch (TransportFailure) {
            throw new RegistrarUnavailable('transport');
        }
        $status = $response->status;
        if ($status === 401 || $status === 403) {
            throw new RegistrarUnavailable('unauthorised');
        }
        if ($status === 429) {
            throw new RegistrarUnavailable('rate_limited');
        }
        if ($status < 200 || $status > 299) {
            throw new RegistrarUnavailable('provider_error');
        }
        // go54 labels its JSON text/html, so the body is parsed whatever the content type says.
        try {
            $document = ExactJson::decode($response->body);
        } catch (MalformedProviderResponse) {
            throw new RegistrarUnavailable('malformed');
        }
        if (array_key_exists('error', $document)) {
            throw new RegistrarUnavailable('provider_error');
        }
        if (!array_is_list($document)) {
            throw new RegistrarUnavailable('malformed');
        }
        if (count($document) > self::MAX_ITEMS) {
            throw new RegistrarUnavailable('too_many_pages');
        }

        $items = [];
        $refused = [];
        $skipped = [];
        $seen = [];
        $naira = 0;
        $fields = new FeedFieldInventory();
        foreach ($document as $raw) {
            $fields->add($raw);
            if (is_array($raw) && is_string($raw['currencyCode'] ?? null) && strtoupper(trim($raw['currencyCode'])) === Go54TldParser::CURRENCY) {
                $naira++;
            }
            $result = Go54TldParser::parse($raw);
            if ($result instanceof SkippedTld) {
                $refused[$result->reason] = ($refused[$result->reason] ?? 0) + 1;
                // Items in another currency are counted, not listed: they are expected, not faults.
                if ($result->reason !== 'other_currency') {
                    $skipped[] = $result;
                }
                continue;
            }
            if (isset($seen[$result->tld->value])) {
                $refused['duplicate'] = ($refused['duplicate'] ?? 0) + 1;
                $skipped[] = new SkippedTld($result->tld->value, 'duplicate');
                continue;
            }
            $seen[$result->tld->value] = true;
            $items[] = $result;
        }
        // GO-11: a reply with no naira item at all is not a price list we understand.
        if ($naira === 0) {
            throw new RegistrarUnavailable('malformed');
        }
        ksort($refused, SORT_STRING);

        return new TldCostList($items, $refused, self::ENVIRONMENT, $skipped, $fields->fields());
    }

    /**
     * The single path to the network: write guard, credential, hourly token,
     * one fixed operation. `{domain}` in a path is filled only with a name
     * DomainNames accepts (PV-24); a form body is only sent with a POST.
     *
     * @param array<string, string>|null $form
     * @throws RegistrarUnavailable|TransportFailure|\PaxofiCloud\Application\Registrar\RegistrarWritesDisabled
     */
    public function call(Go54Operation $op, ?string $domain = null, ?array $form = null): ProviderResponse
    {
        [$method, $path, $action] = $op->spec();
        if (str_contains($path, '{domain}')) {
            if ($domain === null || !DomainNames::isValid($domain)) {
                throw new \InvalidArgumentException('A go54 domain call needs a valid domain name.');
            }
            $path = str_replace('{domain}', $domain, $path);
        }
        if ($form !== null && $method !== 'POST') {
            throw new \InvalidArgumentException('Only a POST carries a form body.');
        }
        $this->guard->check($action, self::PROVIDER);
        try {
            $stored = $this->credentials->load($this->credentialId);
        } catch (\RuntimeException) {
            throw new RegistrarUnavailable('credential_missing');
        }
        $headers = Go54Credential::from($stored)->headers($this->clock->now());

        return $this->transport->send(
            self::BASE_URL,
            new ProviderRequest($method, $path, [], null, ['username' => $headers['username']], $form),
            new ProviderCredential($this->credentialId, $headers['token']),
        );
    }

    /** @throws RegistrarUnavailable|TransportFailure */
    private function send(Go54Operation $op): ProviderResponse
    {
        if ($op === Go54Operation::Lookup) {
            return $this->call($op, null, Go54Availability::form(self::PROBE_LABEL, [self::PROBE_TLD]));
        }

        return $this->call($op);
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
