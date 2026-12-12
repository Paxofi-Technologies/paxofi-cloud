<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DomainSearchSettingsStore;
use PaxofiCloud\Application\Contracts\RdapDirectory;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Lookup coverage and health (THREAT-MODEL-DOMAIN-SEARCH.md DS-26 b, DS-27,
 * DS-29 to DS-31), `catalogue.view`. For every extension a registrar offers:
 * the RDAP server (IANA bootstrap), the WHOIS server only as far as Redis
 * already knows it (the web tier never asks IANA's WHOIS; "not asked yet"
 * is shown as such), whether the
 * registrar check covers it, the last conclusive answer and the latest
 * self-test. An extension on sale with none of RDAP, WHOIS or the registrar
 * is flagged: DNS alone can say taken but never available. Plus the
 * 24-hour health counts per source and server. No searched name appears.
 */
final readonly class LookupCoverage
{
    /** @param string $registrarCheckProvider the registrar the availability check falls back to (DS-18) */
    public function __construct(
        private StaffAuthorizer $authorizer,
        private ExtensionQuotes $quotes,
        private DomainSearchSettingsStore $settings,
        private RdapDirectory $rdap,
        private RedisClient $redis,
        private LookupHealth $health,
        private RegistrarCheckHealth $registrarHealth,
        private Clock $clock,
        private string $registrarCheckProvider,
    ) {
    }

    /**
     * @return array{
     *     extensions: list<array{tld: string, on_sale: bool, mode: string, rdap_server: ?string, whois_server: ?string, whois_asked: bool, registrar: bool, private: bool, dns_only: bool,
     *         last: array{source: string, server: ?string, at: string}|null,
     *         self_test: array{at: string, sources: array<string, array{verdict: string, reason: ?string, server: ?string}>}|null}>,
     *     health: list<array{source: string, server: ?string, answered: int, unknown: int, failed: int, last_failure: ?string, last_failure_at: ?string}>,
     *     registrar: array{outcome: string, asked: int, answered: int, at: string}|null,
     *     self_test: array{started_at: string, total: int, pending: int}|null
     * }
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function report(string $staffId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::CatalogueView, $client);
        $lookups = $this->settings->lookups();
        $extensions = [];
        foreach ($this->quotes->extensions() as $tld) {
            $lookup = $lookups[$tld] ?? null;
            $rdapUrl = $this->rdap->serverFor(WhoisServerDirectory::zone($tld));
            $rdapServer = $rdapUrl === null ? null : LookupOutcome::hostOf($rdapUrl);
            $whoisServer = WhoisServerDirectory::known($this->redis, $tld, $lookup?->whoisServer);
            // Not asked yet is not the same as none: IANA is asked at most 10 times an hour (DS-19).
            $whoisAsked = $whoisServer !== null || WhoisServerDirectory::asked($this->redis, $tld);
            $registrar = in_array($this->registrarCheckProvider, $this->quotes->offeredBy($tld), true);
            $onSale = $this->quotes->quote($tld) !== null;
            // DS-33: the parent registry's RDAP and WHOIS do not cover names under a private extension.
            $private = PrivateExtensions::known($this->redis, $tld) === true;
            $fixedWhois = $lookup?->whoisServer !== null && WhoisReplyReader::isValidServer($lookup->whoisServer);
            $dnsOnly = $onSale && !$registrar && ($private
                ? !$fixedWhois
                : $rdapServer === null && $whoisServer === null && $whoisAsked);
            $extensions[] = [
                'tld' => $tld,
                'on_sale' => $onSale,
                'mode' => $lookup->mode ?? 'auto',
                'rdap_server' => $rdapServer,
                // Under a private extension only a staff-set WHOIS server is asked (DS-33).
                'whois_server' => $private ? ($fixedWhois ? $whoisServer : null) : $whoisServer,
                'whois_asked' => $whoisAsked,
                'registrar' => $registrar,
                'private' => $private,
                'dns_only' => $dnsOnly,
                'last' => $this->health->lastAnswer($tld),
                'self_test' => LookupSelfTest::result($this->redis, $tld),
            ];
        }
        $state = LookupSelfTest::state($this->redis);

        return [
            'extensions' => $extensions,
            'health' => $this->health->summary($this->clock->now()),
            'registrar' => $this->registrarHealth->latest(),
            'self_test' => $state === null ? null : [
                'started_at' => (new \DateTimeImmutable('@' . $state['started']))->format(\DATE_ATOM),
                'total' => $state['total'],
                'pending' => count($state['pending']),
            ],
        ];
    }
}
