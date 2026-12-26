<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Domains\Existing\RegistrarDomain;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainList;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainLister;
use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;

/**
 * The domains in our Spaceship account (THREAT-MODEL-EXISTING-DOMAINS.md ED-1,
 * ED-6), from its published API: `GET /domains` with `take` and `skip`, then
 * for one owner `GET /domains/{domain}` and `GET /contacts/{contact}`. A list
 * that does not add up to its own total is refused (ED-4).
 */
final readonly class SpaceshipDomainList implements RegistrarDomainLister
{
    /** Spaceship's most per page. */
    public const int PAGE = 100;
    private const int MAX_PAGES = 50;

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

    public function listDomains(): RegistrarDomainList
    {
        $domains = [];
        $unreadable = 0;
        $seen = 0;
        $total = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $body = $this->read(SpaceshipOperation::DomainsList, query: ['take' => (string) self::PAGE, 'skip' => (string) $seen, 'orderBy' => 'name']);
            $items = $body['items'] ?? null;
            $count = $body['total'] ?? null;
            if (!is_array($items) || !array_is_list($items) || !is_string($count) || preg_match('/^[0-9]{1,6}$/D', $count) !== 1) {
                throw new RegistrarListFailed(DomainReading::REGISTRAR_ERROR);
            }
            if ($total !== null && (int) $count !== $total) {
                throw new RegistrarListFailed(RegistrarListFailed::INCOMPLETE);
            }
            $total = (int) $count;
            foreach ($items as $item) {
                $seen++;
                $name = is_array($item) && is_string($item['name'] ?? null) ? strtolower($item['name']) : '';
                if (!is_array($item) || !RegistrarDomain::isName($name)) {
                    $unreadable++;
                    continue;
                }
                $domains[$name] = new RegistrarDomain(
                    $name,
                    ($item['lifecycleStatus'] ?? null) === 'registered',
                    SpaceshipRegistrar::expirationDate($item['registrationDate'] ?? null),
                    SpaceshipRegistrar::expirationDate($item['expirationDate'] ?? null),
                    is_bool($item['autoRenew'] ?? null) ? $item['autoRenew'] : null,
                );
            }
            if ($seen >= $total || $items === []) {
                break;
            }
        }
        if ($seen !== $total || count($domains) + $unreadable !== $total) {
            throw new RegistrarListFailed(RegistrarListFailed::INCOMPLETE);
        }

        return new RegistrarDomainList(array_values($domains), $unreadable);
    }

    public function ownerEmail(string $domain): ?string
    {
        $info = $this->read(SpaceshipOperation::DomainInfo, $domain);
        $contacts = $info['contacts'] ?? null;
        if (!is_string($info['name'] ?? null) || strtolower($info['name']) !== $domain || !is_array($contacts)) {
            throw new RegistrarListFailed(DomainReading::REGISTRAR_ERROR);
        }
        $registrant = $contacts['registrant'] ?? null;
        if (!is_string($registrant) || preg_match(SpaceshipClient::CONTACT_ID, $registrant) !== 1) {
            return null;
        }
        $email = $this->read(SpaceshipOperation::ContactInfo, contact: $registrant)['email'] ?? null;

        return is_string($email) && $email !== '' ? $email : null;
    }

    /**
     * @param array<string, string> $query
     * @return array<array-key, mixed>
     */
    private function read(SpaceshipOperation $operation, ?string $domain = null, array $query = [], ?string $contact = null): array
    {
        try {
            $response = $this->client->call($operation, $domain, null, $query, $contact);
        } catch (RegistrarUnavailable $e) {
            throw new RegistrarListFailed($e->reason === 'credential_missing' ? DomainReading::CREDENTIAL_MISSING : DomainReading::REGISTRAR_ERROR);
        }
        $failed = RegistrarListFailed::ofStatus($response->status);
        if ($failed !== null) {
            throw $failed;
        }
        try {
            return ExactJson::decode($response->body);
        } catch (MalformedProviderResponse) {
            throw new RegistrarListFailed(DomainReading::REGISTRAR_ERROR);
        }
    }
}
