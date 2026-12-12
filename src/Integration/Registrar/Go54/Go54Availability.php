<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Provisioning\Registration\DomainNames;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;

/**
 * go54's registrar availability check (THREAT-MODEL-DOMAIN-PRICING.md GO-14):
 * `POST /domains/lookup`, one call per label with all of its extensions, as
 * go54's own module sends it. Only `sld`, `tld` and `status` of each item
 * are read, and only for names we asked about. Premium is not asked for.
 */
final readonly class Go54Availability implements AvailabilityChecker
{
    private const int MAX_NAMES = 6;
    private const array STATUSES = ['available' => 'available', 'registered' => 'taken', 'reserved' => 'unavailable'];

    public function __construct(private Go54Client $client)
    {
    }

    public function checkAvailability(array $domains): array
    {
        $domains = array_values(array_unique(array_map('strtolower', $domains)));
        if ($domains === [] || count($domains) > self::MAX_NAMES) {
            throw new \InvalidArgumentException('Ask about 1 to 6 domains at a time.');
        }
        /** @var array<string, list<string>> $byLabel */
        $byLabel = [];
        foreach ($domains as $domain) {
            if (!DomainNames::isValid($domain)) {
                throw new \InvalidArgumentException('Not a domain name.');
            }
            [$label, $tld] = explode('.', $domain, 2);
            $byLabel[$label][] = $tld;
        }
        $answers = [];
        foreach ($byLabel as $label => $tlds) {
            $answers += $this->lookup((string) $label, $tlds);
        }

        return $answers;
    }

    /**
     * The lookup form of GO-14 (2), also used by the API check (GO-15).
     *
     * @param list<string> $tlds
     * @return array<string, string>
     */
    public static function form(string $label, array $tlds): array
    {
        $form = ['searchTerm' => $label, 'punyCodeSearchTerm' => $label, 'isIdnDomain' => '0', 'premiumEnabled' => '0', 'isWhmcs' => '1'];
        foreach ($tlds as $i => $tld) {
            $form['tldsToInclude[' . $i . ']'] = '.' . $tld;
        }

        return $form;
    }

    /**
     * @param list<string> $tlds
     * @return array<string, AvailabilityAnswer>
     * @throws RegistrarUnavailable
     */
    private function lookup(string $label, array $tlds): array
    {
        try {
            $response = $this->client->call(Go54Operation::Lookup, null, self::form($label, $tlds));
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
        $asked = array_flip(array_map(static fn (string $tld): string => $label . '.' . $tld, $tlds));
        $answers = [];
        foreach ($document as $item) {
            if (!is_array($item) || !is_string($item['sld'] ?? null) || !is_string($item['tld'] ?? null) || !is_string($item['status'] ?? null)) {
                continue;
            }
            $domain = strtolower($item['sld']) . '.' . strtolower(ltrim($item['tld'], '.'));
            if (!isset($asked[$domain]) || isset($answers[$domain])) {
                continue;
            }
            $answers[$domain] = new AvailabilityAnswer(self::STATUSES[strtolower($item['status'])] ?? 'unknown');
        }

        return $answers;
    }
}
