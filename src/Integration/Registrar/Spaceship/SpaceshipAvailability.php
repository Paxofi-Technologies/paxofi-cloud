<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Registrar\OneName;

/**
 * Spaceship's own check of one name before a registration that failed over
 * to it (THREAT-MODEL-PROVISIONING.md PV-378 to PV-381). Any premium price
 * makes the name premium. The price-class check (PV-94) still runs after it.
 */
final readonly class SpaceshipAvailability implements AvailabilityChecker
{
    public function __construct(private SpaceshipClient $client)
    {
    }

    public function checkAvailability(array $domains): array
    {
        $domain = OneName::of($domains);
        $response = $this->client->call(SpaceshipOperation::DomainAvailable, $domain);
        if (!OneName::answered($response->status)) {
            return [$domain => AvailabilityAnswer::unknown()];
        }
        try {
            $document = ExactJson::decode($response->body);
        } catch (MalformedProviderResponse) {
            throw new RegistrarUnavailable('malformed');
        }
        if (!is_string($document['domain'] ?? null) || strtolower($document['domain']) !== $domain) {
            throw new RegistrarUnavailable('malformed');
        }
        $premium = $document['premiumPricing'] ?? null;

        return [$domain => match ($document['result'] ?? null) {
            'taken' => new AvailabilityAnswer('taken'),
            'available' => is_array($premium) ? new AvailabilityAnswer('available', $premium !== []) : AvailabilityAnswer::unknown(),
            default => AvailabilityAnswer::unknown(),
        }];
    }
}
