<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;
use PaxofiCloud\Application\Domains\Existing\RegistrarRenewalSetting;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;

/**
 * `POST domains/renewal-mode`, then `domains/info` to see that it holds
 * (THREAT-MODEL-EXISTING-DOMAINS.md ED-25, E-15). Tried on OTE on 26 Dec
 * 2026: 1 reads back as "AutoRenew" and 2 as "AutoExpire"; the reply is 204.
 */
final readonly class DomainNameApiRenewalSetting implements RegistrarRenewalSetting
{
    private const int OFF = 2;

    public function __construct(private DomainNameApiClient $client)
    {
    }

    public function provider(): string
    {
        return DomainNameApiClient::PROVIDER;
    }

    public function simulated(): bool
    {
        return false;
    }

    public function turnOff(string $domain): bool
    {
        $this->call(DomainNameApiOperation::RenewalMode, [], ['domainName' => $domain, 'renewalMode' => self::OFF]);
        try {
            $info = ExactJson::decode($this->call(DomainNameApiOperation::DomainInfo, ['DomainName' => $domain])->body);
        } catch (MalformedProviderResponse) {
            throw new RegistrarListFailed(DomainReading::REGISTRAR_ERROR);
        }

        return is_string($info['domainName'] ?? null) && strtolower($info['domainName']) === $domain && self::renewsItself($info['renewalMode'] ?? null) === false;
    }

    /** Null for a word we do not know: never taken as off (ED-24). */
    public static function renewsItself(mixed $mode): ?bool
    {
        return match ($mode) {
            'AutoRenew' => true,
            'AutoExpire' => false,
            default => null,
        };
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string|int>|null $json
     */
    private function call(DomainNameApiOperation $operation, array $query = [], ?array $json = null): ProviderResponse
    {
        try {
            $response = $this->client->call($operation, $query, $json);
        } catch (RegistrarUnavailable $e) {
            throw new RegistrarListFailed($e->reason === 'credential_missing' ? DomainReading::CREDENTIAL_MISSING : DomainReading::REGISTRAR_ERROR);
        }
        $failed = RegistrarListFailed::ofStatus($response->status);
        if ($failed !== null) {
            throw $failed;
        }

        return $response;
    }
}
