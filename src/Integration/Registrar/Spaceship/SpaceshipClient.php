<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Contracts\DomainAvailabilityCheck;
use PaxofiCloud\Application\Contracts\DomainPriceFeed;
use PaxofiCloud\Application\Registrar\AvailabilityAnswer;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\FeedFieldInventory;
use PaxofiCloud\Domain\Registrar\SkippedTld;
use PaxofiCloud\Domain\Registrar\TldCostList;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredentialSource;

/**
 * Spaceship adapter (THREAT-MODEL-DOMAIN-PRICING.md §8.3 and §8.7). Our own
 * client, no SDK. It reads the bulk availability check (SP-3), the TLD price
 * list for the daily sync (SP-8 to SP-10) and, for registration, the calls of
 * THREAT-MODEL-PROVISIONING.md PV-93.
 *
 * The secret goes in the endpoint's `X-API-Secret` header and the key in
 * `X-API-Key`; neither is ever in a URL, a log or an error (SP-2). The call
 * asks the write guard first (DR-4). A 429 is retried only while paging the
 * price list, a bounded number of times (SP-8); every other call is one
 * request.
 */
final readonly class SpaceshipClient implements DomainAvailabilityCheck, DomainPriceFeed
{
    public const string PROVIDER = 'spaceship';
    public const string BASE_URL = 'https://spaceship.dev/api/v1';
    /** SP-10: Spaceship has no sandbox, so its costs are always live. */
    public const string ENVIRONMENT = 'live';
    public const int MAX_RESPONSE_BYTES = 262_144;
    /** SP-8: the most Spaceship returns per page. */
    public const int PAGE_SIZE = 25;
    public const int MAX_PAGES = 80;
    public const int MAX_ITEMS = 2000;
    /** SP-8: at least this long between pages (the limit is 25 pricing calls in 5 seconds). */
    public const int PAUSE_MS = 300;
    /** SP-8: a 429 is retried this many times per page, after these pauses. */
    private const array RATE_LIMIT_WAITS_MS = [2_000, 4_000, 8_000];
    private const string NAME = '/^(?=.{4,255}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/';

    public function __construct(
        private ProviderTransport $transport,
        private ProviderCredentialSource $credentials,
        private string $credentialId,
        private RegistrarWriteGuard $guard,
        /** @var (\Closure(int): void)|null sleeps for the given milliseconds; null sleeps for real */
        private ?\Closure $pause = null,
    ) {
    }

    public static function endpoint(): ProviderEndpoint
    {
        return new ProviderEndpoint(self::BASE_URL, 'X-API-Secret', '');
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * SP-8, SP-9: the whole TLD price list, page by page. The environment is
     * always `live`: Spaceship has no sandbox (SP-10).
     */
    public function fetchAll(): TldCostList
    {
        [$method, $path, $action] = SpaceshipOperation::TldPricing->spec();
        $this->guard->check($action, self::PROVIDER);
        $credential = $this->credential();

        $items = [];
        $refused = [];
        $skipped = [];
        $names = [];
        $rows = 0;
        $fields = new FeedFieldInventory();
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            if ($page > 0) {
                $this->sleep(self::PAUSE_MS);
            }
            $document = $this->pricePage($method, $path, $rows, $credential);
            $total = self::count($document['total'] ?? null);
            $list = $document['items'] ?? null;
            if ($total === null || !is_array($list) || ($list !== [] && !array_is_list($list))) {
                throw new RegistrarUnavailable('malformed');
            }
            if ($total > self::MAX_ITEMS) {
                throw new RegistrarUnavailable('too_many_pages');
            }

            $added = 0;
            foreach ($list as $raw) {
                if (++$rows > self::MAX_ITEMS) {
                    throw new RegistrarUnavailable('too_many_pages');
                }
                $fields->add($raw);
                // A page counts as progress when it names any extension not seen before, usable or not.
                $name = is_array($raw) && is_string($raw['tld'] ?? null) ? strtolower(ltrim($raw['tld'], '.')) : '';
                if ($name !== '' && !isset($names[$name])) {
                    $names[$name] = false;
                    $added++;
                }
                $result = SpaceshipTldParser::parse($raw);
                if ($result instanceof SkippedTld) {
                    $refused[$result->reason] = ($refused[$result->reason] ?? 0) + 1;
                    $skipped[] = $result;
                    continue;
                }
                if ($names[$result->tld->value] ?? false) {
                    $refused['duplicate'] = ($refused['duplicate'] ?? 0) + 1;
                    $skipped[] = new SkippedTld($result->tld->value, 'duplicate');
                    continue;
                }
                $names[$result->tld->value] = true;
                $items[] = $result;
            }

            // The list ends when we have everything it said it had, on a short page, or when a page adds nothing.
            if ($rows >= $total || count($list) < self::PAGE_SIZE || $added === 0) {
                ksort($refused, SORT_STRING);

                return new TldCostList($items, $refused, self::ENVIRONMENT, $skipped, $fields->fields());
            }
        }

        throw new RegistrarUnavailable('too_many_pages');
    }

    public function check(array $names): array
    {
        if ($names === [] || count($names) > self::MAX_NAMES || count(array_unique($names)) !== count($names)) {
            throw new \InvalidArgumentException('Between 1 and 20 different names per availability check.');
        }
        foreach ($names as $name) {
            if (preg_match(self::NAME, $name) !== 1) {
                throw new \InvalidArgumentException('Availability names must be lower-case ASCII domain names.');
            }
        }

        [$method, $path, $action] = SpaceshipOperation::Availability->spec();
        $this->guard->check($action, self::PROVIDER);
        $credential = $this->credential();

        try {
            $response = $this->transport->send(
                self::BASE_URL,
                new ProviderRequest($method, $path, [], ['domains' => $names], $credential->keyHeader()),
                $credential->secret($this->credentialId),
            );
        } catch (TransportFailure) {
            throw new RegistrarUnavailable('transport');
        }

        return self::answers($response->status, $response->body, $names);
    }

    /**
     * One call for registration (THREAT-MODEL-PROVISIONING.md PV-93): the write
     * guard first, then the credential, then exactly one request with no retry.
     * The raw response goes back for the registrar to classify.
     *
     * @param array<string, mixed>|null $json
     * @throws RegistrarWritesDisabled when the operation is a write and writes are off (DR-4)
     * @throws RegistrarUnavailable credential_missing, credential_invalid or transport
     */
    public function call(SpaceshipOperation $operation, ?string $domain = null, ?array $json = null): ProviderResponse
    {
        [$method, $template, $action] = $operation->spec();
        if (in_array($operation, [SpaceshipOperation::Availability, SpaceshipOperation::TldPricing], true) || $operation->needsDomain() !== ($domain !== null)) {
            throw new \LogicException('This Spaceship operation does not go through call() this way.');
        }
        $this->guard->check($action, self::PROVIDER);
        $credential = $this->credential();
        try {
            return $this->transport->send(
                self::BASE_URL,
                new ProviderRequest($method, str_replace('{domain}', (string) $domain, $template), [], $json, $credential->keyHeader()),
                $credential->secret($this->credentialId),
            );
        } catch (TransportFailure) {
            throw new RegistrarUnavailable('transport');
        }
    }

    /**
     * One page of the price list, with bounded 429 retries (SP-8). Fixed
     * reasons from the HTTP status (SP-10); Spaceship's text is never kept.
     *
     * @return array<array-key, mixed>
     * @throws RegistrarUnavailable
     */
    private function pricePage(string $method, string $path, int $skip, SpaceshipCredential $credential): array
    {
        foreach ([...self::RATE_LIMIT_WAITS_MS, null] as $wait) {
            try {
                $response = $this->transport->send(
                    self::BASE_URL,
                    new ProviderRequest($method, $path, ['take' => self::PAGE_SIZE, 'skip' => $skip], null, $credential->keyHeader()),
                    $credential->secret($this->credentialId),
                );
            } catch (TransportFailure) {
                throw new RegistrarUnavailable('transport');
            }
            if ($response->status === 429 && $wait !== null) {
                $this->sleep($wait);
                continue;
            }
            if (in_array($response->status, [301, 302, 401, 403], true)) {
                throw new RegistrarUnavailable('unauthorised');
            }
            if ($response->status === 429) {
                throw new RegistrarUnavailable('rate_limited');
            }
            if ($response->status < 200 || $response->status > 299) {
                throw new RegistrarUnavailable('provider_error');
            }
            try {
                return ExactJson::decode($response->body);
            } catch (MalformedProviderResponse) {
                throw new RegistrarUnavailable('malformed');
            }
        }

        throw new RegistrarUnavailable('rate_limited');
    }

    private function sleep(int $milliseconds): void
    {
        if ($this->pause !== null) {
            ($this->pause)($milliseconds);

            return;
        }
        usleep($milliseconds * 1000);
    }

    private static function count(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^(0|[1-9][0-9]{0,9})$/', $value) === 1 ? (int) $value : null;
    }

    /** @throws RegistrarUnavailable credential_missing or credential_invalid */
    private function credential(): SpaceshipCredential
    {
        try {
            $stored = $this->credentials->load($this->credentialId);
        } catch (\RuntimeException) {
            throw new RegistrarUnavailable('credential_missing');
        }

        return SpaceshipCredential::from($stored);
    }

    /**
     * Fixed reasons from the HTTP status; Spaceship's own text is never kept.
     * Answers for names we did not ask about, or repeated answers, are dropped.
     *
     * @param list<string> $asked
     * @return list<AvailabilityAnswer>
     */
    private static function answers(int $status, string $body, array $asked): array
    {
        if (in_array($status, [301, 302, 401, 403], true)) {
            throw new RegistrarUnavailable('unauthorised');
        }
        if ($status === 429) {
            throw new RegistrarUnavailable('rate_limited');
        }
        if ($status < 200 || $status > 299) {
            throw new RegistrarUnavailable('provider_error');
        }
        try {
            $document = ExactJson::decode($body, 8);
        } catch (MalformedProviderResponse) {
            throw new RegistrarUnavailable('malformed');
        }
        $list = $document['domains'] ?? null;
        if (!is_array($list) || !array_is_list($list)) {
            throw new RegistrarUnavailable('malformed');
        }

        $wanted = array_fill_keys($asked, true);
        $answers = [];
        foreach ($list as $raw) {
            $domain = is_array($raw) && is_string($raw['domain'] ?? null) ? strtolower($raw['domain']) : null;
            if ($domain === null || !isset($wanted[$domain])) {
                continue;
            }
            unset($wanted[$domain]);
            $answers[] = self::answer($domain, $raw);
        }

        return $answers;
    }

    /** @param array<array-key, mixed> $raw */
    private static function answer(string $domain, array $raw): AvailabilityAnswer
    {
        $result = $raw['result'] ?? null;
        $result = is_string($result) && preg_match(AvailabilityAnswer::WORD, $result) === 1 ? $result : 'other';

        $register = null;
        $other = [];
        $pricing = $raw['premiumPricing'] ?? null;
        foreach (is_array($pricing) && array_is_list($pricing) ? $pricing : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['operation'] ?? null) || !is_string($entry['price'] ?? null)) {
                continue;
            }
            $operation = strtolower($entry['operation']);
            if (preg_match(AvailabilityAnswer::WORD, $operation) !== 1) {
                continue;
            }
            try {
                // A zero, negative or unreadable price is no price.
                $price = CostAmount::fromDecimalText(CostCurrency::USD, $entry['price']);
            } catch (\InvalidArgumentException) {
                continue;
            }
            $currency = is_string($entry['currency'] ?? null) ? strtoupper($entry['currency']) : '';
            if ($operation === 'register') {
                if ($currency === 'USD' && $register === null) {
                    $register = $price;
                }
                continue;
            }
            if (count($other) < AvailabilityAnswer::MAX_OTHER_OPERATIONS) {
                $other[$operation] = true;
            }
        }
        $other = array_keys($other);
        sort($other, SORT_STRING);

        return new AvailabilityAnswer($domain, $result, $register, $other);
    }
}
