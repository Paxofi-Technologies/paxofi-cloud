<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Namecheap;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Registrar\OneName;

/**
 * Namecheap's own check of one name before a registration that failed over
 * to it (THREAT-MODEL-PROVISIONING.md PV-378 to PV-381). Only an exact
 * "available, not premium, no early-access fee" for our name is available.
 */
final readonly class NamecheapAvailability implements AvailabilityChecker
{
    /** PV-380: Namecheap does not sell the extension. */
    private const string EXTENSION_NOT_SOLD = '2030280';

    public function __construct(private NamecheapClient $client)
    {
    }

    public function checkAvailability(array $domains): array
    {
        $domain = OneName::of($domains);
        $response = $this->client->post(NamecheapOperation::DomainsCheck, ['DomainList' => $domain]);
        if (!OneName::answered($response->status)) {
            return [$domain => AvailabilityAnswer::unknown()];
        }
        try {
            $reply = NamecheapReply::parse($response->body, 'DomainCheckResult', ['Domain', 'Available', 'ErrorNo', 'IsPremiumName', 'EapFee']);
        } catch (MalformedProviderResponse) {
            throw new RegistrarUnavailable('malformed');
        }
        if (!$reply->ok) {
            if ($reply->errors === [self::EXTENSION_NOT_SOLD]) {
                return [$domain => AvailabilityAnswer::unknown()];
            }

            throw new RegistrarUnavailable(NamecheapClient::errorReason($reply->errors));
        }
        $result = $reply->result ?? [];
        if (strtolower($result['Domain'] ?? '') !== $domain) {
            throw new RegistrarUnavailable('malformed');
        }

        return [$domain => self::answer($result)];
    }

    /** @param array<string, string> $result */
    private static function answer(array $result): AvailabilityAnswer
    {
        if (!in_array($result['ErrorNo'] ?? '', ['', '0'], true)) {
            return AvailabilityAnswer::unknown();
        }
        $premium = strtolower($result['IsPremiumName'] ?? '');
        // A fee that is absent, empty or zero is no fee; anything else is an early-access price (PV-380).
        $earlyAccess = preg_match('/^(?:0+(?:\.0+)?)?$/D', $result['EapFee'] ?? '') !== 1;

        return match (true) {
            strtolower($result['Available'] ?? '') === 'false' => new AvailabilityAnswer('taken'),
            strtolower($result['Available'] ?? '') !== 'true' => AvailabilityAnswer::unknown(),
            $premium === 'true' || $earlyAccess => new AvailabilityAnswer('available', true),
            $premium === 'false' => new AvailabilityAnswer('available'),
            default => AvailabilityAnswer::unknown(),
        };
    }
}
