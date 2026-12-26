<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;
use PaxofiCloud\Application\Domains\Existing\RegistrarRenewalSetting;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;

/**
 * `PUT domains/{domain}/autorenew`, then the domain read again
 * (THREAT-MODEL-EXISTING-DOMAINS.md ED-25, E-15), from Spaceship's published
 * API. Not tried on a real account yet; the key needs `domains:write`.
 */
final readonly class SpaceshipRenewalSetting implements RegistrarRenewalSetting
{
    public function __construct(private SpaceshipClient $client)
    {
    }

    public function provider(): string
    {
        return SpaceshipClient::PROVIDER;
    }

    public function simulated(): bool
    {
        return false;
    }

    public function turnOff(string $domain): bool
    {
        $this->call(SpaceshipOperation::DomainAutoRenew, $domain, ['isEnabled' => false]);
        try {
            $info = ExactJson::decode($this->call(SpaceshipOperation::DomainInfo, $domain)->body);
        } catch (MalformedProviderResponse) {
            throw new RegistrarListFailed(DomainReading::REGISTRAR_ERROR);
        }

        return is_string($info['name'] ?? null) && strtolower($info['name']) === $domain && ($info['autoRenew'] ?? null) === false;
    }

    /** @param array<string, bool>|null $json */
    private function call(SpaceshipOperation $operation, string $domain, ?array $json = null): ProviderResponse
    {
        try {
            $response = $this->client->call($operation, $domain, $json);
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
