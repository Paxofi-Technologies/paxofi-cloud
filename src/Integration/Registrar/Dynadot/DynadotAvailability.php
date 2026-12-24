<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Dynadot;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Registrar\OneName;

/**
 * Dynadot's own check of one name before a registration that failed over to
 * it (THREAT-MODEL-PROVISIONING.md PV-378 to PV-381). Only an exact
 * "available, not premium" for our name is available; the price is ignored.
 */
final readonly class DynadotAvailability implements AvailabilityChecker
{
    public function __construct(private DynadotClient $client)
    {
    }

    public function checkAvailability(array $domains): array
    {
        $domain = OneName::of($domains);
        $response = $this->client->call(DynadotOperation::Search, $domain, null, ['show_price' => 'true', 'currency' => 'usd']);
        if (!OneName::answered($response->status)) {
            return [$domain => AvailabilityAnswer::unknown()];
        }
        try {
            $document = ExactJson::decode($response->body);
        } catch (MalformedProviderResponse) {
            throw new RegistrarUnavailable('malformed');
        }
        // DY-7: the body carries its own status code, which counts.
        $code = $document['code'] ?? null;
        if (!is_string($code) || preg_match('/^[1-5][0-9]{2}$/D', $code) !== 1) {
            throw new RegistrarUnavailable('malformed');
        }
        if (!OneName::answered((int) $code)) {
            return [$domain => AvailabilityAnswer::unknown()];
        }
        $data = $document['data'] ?? null;
        if (!is_array($data) || !is_string($data['domain_name'] ?? null) || strtolower($data['domain_name']) !== $domain) {
            throw new RegistrarUnavailable('malformed');
        }
        $available = is_string($data['available'] ?? null) ? strtolower($data['available']) : '';
        $premium = is_string($data['premium'] ?? null) ? strtolower($data['premium']) : '';

        return [$domain => match (true) {
            $available === 'no' => new AvailabilityAnswer('taken'),
            $available === 'yes' && $premium === 'yes' => new AvailabilityAnswer('available', true),
            $available === 'yes' && $premium === 'no' => new AvailabilityAnswer('available'),
            default => AvailabilityAnswer::unknown(),
        }];
    }
}
