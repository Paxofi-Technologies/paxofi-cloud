<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Domains\Existing\RegistrarDomain;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainList;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainLister;
use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;

/**
 * `GET domains` and `GET domains/info`, both reads, as answered on OTE on 26
 * Dec 2026 (THREAT-MODEL-EXISTING-DOMAINS.md ED-1). `domains/info` also holds
 * the transfer code: only the registrant's email is taken from it.
 */
final readonly class DomainNameApiDomainList implements RegistrarDomainLister
{
    public const int PAGE = 100;
    private const int MAX_PAGES = 50;
    /** The list's number for a domain that `domains/info` calls "Active". */
    private const string ACTIVE = '0';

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

    public function listDomains(): RegistrarDomainList
    {
        $domains = [];
        $unreadable = 0;
        $seen = 0;
        $total = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $body = $this->read(DomainNameApiOperation::DomainList, ['SkipCount' => (string) ($page * self::PAGE), 'MaxResultCount' => (string) self::PAGE]);
            $items = $body['items'] ?? null;
            $count = $body['totalCount'] ?? null;
            // ExactJson gives every number as its text.
            if (!is_array($items) || !is_string($count) || preg_match('/^[0-9]{1,9}$/D', $count) !== 1) {
                throw new RegistrarListFailed(DomainReading::REGISTRAR_ERROR);
            }
            if ($total !== null && (int) $count !== $total) {
                // Something was added or removed between two pages, so one may have been skipped.
                throw new RegistrarListFailed(RegistrarListFailed::INCOMPLETE);
            }
            $total = (int) $count;
            foreach ($items as $item) {
                $seen++;
                $domain = is_array($item) ? self::domain($item) : null;
                if ($domain === null) {
                    $unreadable++;
                } else {
                    $domains[$domain->name] = $domain;
                }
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
        $body = $this->read(DomainNameApiOperation::DomainInfo, ['DomainName' => $domain]);
        $name = $body['domainName'] ?? null;
        if (!is_string($name) || strtolower($name) !== $domain) {
            throw new RegistrarListFailed(DomainReading::REGISTRAR_ERROR);
        }
        $emails = [];
        foreach (is_array($body['contacts'] ?? null) ? $body['contacts'] : [] as $contact) {
            if (is_array($contact) && is_string($contact['contactType'] ?? null) && strcasecmp($contact['contactType'], 'Registrant') === 0) {
                $emails[] = is_string($contact['eMail'] ?? null) ? trim($contact['eMail']) : '';
            }
        }

        return count($emails) === 1 && $emails[0] !== '' ? $emails[0] : null;
    }

    /** @param array<array-key, mixed> $item */
    private static function domain(array $item): ?RegistrarDomain
    {
        foreach ([$item['domainName'] ?? null, $item['domainNameIdn'] ?? null] as $name) {
            // An internationalised name comes in both forms; ours is the ASCII one.
            if (is_string($name) && RegistrarDomain::isName(strtolower($name))) {
                return new RegistrarDomain(
                    strtolower($name),
                    ($item['status'] ?? null) === self::ACTIVE,
                    DomainNameApiRenewalReply::date($item['startDate'] ?? null),
                    DomainNameApiRenewalReply::date($item['expirationDate'] ?? null),
                    DomainNameApiRenewalSetting::renewsItself($item['renewalMode'] ?? null),
                );
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $query
     * @return array<array-key, mixed>
     */
    private function read(DomainNameApiOperation $operation, array $query): array
    {
        try {
            $response = $this->client->call($operation, $query);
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
