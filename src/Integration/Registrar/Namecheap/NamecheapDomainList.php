<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Namecheap;

use PaxofiCloud\Application\Domains\Existing\RegistrarDomain;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainList;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainLister;
use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;

/**
 * `domains.getList` and `domains.getContacts`, both reads
 * (THREAT-MODEL-EXISTING-DOMAINS.md ED-1). Not yet tried on the real account
 * (section 7): a reply of any other shape is an error, never an empty list.
 */
final readonly class NamecheapDomainList implements RegistrarDomainLister
{
    public const int PAGE = 100;
    private const int MAX_PAGES = 50;

    public function __construct(private NamecheapClient $client)
    {
    }

    public function provider(): string
    {
        return NamecheapClient::PROVIDER;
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
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $body = $this->read(NamecheapOperation::DomainsGetList, ['ListType' => 'ALL', 'Page' => (string) $page, 'PageSize' => (string) self::PAGE, 'SortBy' => 'NAME']);
            try {
                $list = NamecheapItems::parse($body, 'Domain', ['Name', 'Created', 'Expires', 'IsExpired']);
            } catch (MalformedProviderResponse) {
                throw new RegistrarListFailed(DomainReading::REGISTRAR_ERROR);
            }
            if (!$list->ok) {
                throw self::refused($list->errors);
            }
            if ($list->total === null) {
                throw new RegistrarListFailed(DomainReading::REGISTRAR_ERROR);
            }
            if ($total !== null && $list->total !== $total) {
                throw new RegistrarListFailed(RegistrarListFailed::INCOMPLETE);
            }
            $total = $list->total;
            foreach ($list->items as $item) {
                $seen++;
                $name = strtolower($item['Name'] ?? '');
                if (!RegistrarDomain::isName($name)) {
                    $unreadable++;
                    continue;
                }
                $domains[$name] = new RegistrarDomain(
                    $name,
                    strtolower($item['IsExpired'] ?? '') === 'false',
                    NamecheapRegistrar::expiredDate($item['Created'] ?? null),
                    NamecheapRegistrar::expiredDate($item['Expires'] ?? null),
                );
            }
            if ($seen >= $total || $list->items === []) {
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
        try {
            $contact = NamecheapRegistrantEmail::parse($this->read(NamecheapOperation::DomainsGetContacts, ['DomainName' => $domain]));
        } catch (MalformedProviderResponse) {
            throw new RegistrarListFailed(DomainReading::REGISTRAR_ERROR);
        }
        if ($contact->errors !== []) {
            throw self::refused($contact->errors);
        }
        if ($contact->domain !== $domain) {
            throw new RegistrarListFailed(DomainReading::REGISTRAR_ERROR);
        }

        return $contact->email;
    }

    /** @param list<string> $errors */
    private static function refused(array $errors): RegistrarListFailed
    {
        return new RegistrarListFailed(NamecheapClient::errorReason($errors) === 'unauthorised' ? DomainReading::UNAUTHORISED : DomainReading::REGISTRAR_ERROR);
    }

    /** @param array<string, string> $parameters */
    private function read(NamecheapOperation $operation, array $parameters): string
    {
        try {
            $response = $this->client->post($operation, $parameters);
        } catch (RegistrarUnavailable $e) {
            throw new RegistrarListFailed($e->reason === 'credential_missing' ? DomainReading::CREDENTIAL_MISSING : DomainReading::REGISTRAR_ERROR);
        }
        $failed = RegistrarListFailed::ofStatus($response->status);
        if ($failed !== null) {
            throw $failed;
        }

        return $response->body;
    }
}
