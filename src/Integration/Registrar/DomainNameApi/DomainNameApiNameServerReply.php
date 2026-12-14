<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;

/**
 * The fixed classification of DomainNameAPI's answer to a name server change
 * (THREAT-MODEL-PROVISIONING.md PV-172). Only the status, `success` and
 * `error.code` are read; DomainNameAPI's message text is never read or kept.
 */
final class DomainNameApiNameServerReply
{
    /** Seen on OTE: the registry refused the change, e.g. "ns not found" for an unknown host (403). */
    public const string REGISTRY_REFUSED_PREFIX = 'Dna.DomainService:Epp:';

    public static function of(ProviderResponse $response): JobOutcome
    {
        $status = $response->status;
        $body = self::json($response);
        $error = self::errorCode($body);
        if ($status >= 200 && $status <= 299) {
            // A 2xx that says it did not succeed is a refusal, for staff (as PV-119).
            return ($body['success'] ?? null) === false ? JobOutcome::needsStaff('registrar_refused') : JobOutcome::succeeded();
        }

        return match (true) {
            // Checked before the 403 rule: the registry's refusal comes back as a 403.
            $error !== null && str_starts_with($error, self::REGISTRY_REFUSED_PREFIX) => JobOutcome::failed('nameservers_refused'),
            $error === DomainNameApiRenewalReply::DOMAIN_NOT_FOUND, $status === 404 => JobOutcome::needsStaff('domain_not_at_registrar'),
            in_array($status, [301, 302, 401, 403], true) => JobOutcome::needsStaff('registrar_unauthorised'),
            in_array($status, [400, 422], true) => JobOutcome::needsStaff('registrar_refused'),
            $status === 429 => JobOutcome::retry('rate_limited'),
            default => JobOutcome::retry('provider_error'),
        };
    }

    /** @return array<array-key, mixed>|null */
    private static function json(ProviderResponse $response): ?array
    {
        try {
            return $response->body === '' ? null : ExactJson::decode($response->body);
        } catch (MalformedProviderResponse) {
            return null;
        }
    }

    /** @param array<array-key, mixed>|null $body */
    private static function errorCode(?array $body): ?string
    {
        $error = $body['error'] ?? null;
        $code = is_array($error) ? ($error['code'] ?? null) : ($body['code'] ?? null);

        return is_string($code) ? $code : null;
    }
}
