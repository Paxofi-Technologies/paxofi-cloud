<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Contracts\DnsProbe;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;

/**
 * Asks every source about a name, whatever the extension's lookup mode, for
 * the staff test and the daily self-test (THREAT-MODEL-DOMAIN-SEARCH.md
 * DS-28, DS-31). Provider worker only. The per-server limits of RDAP and
 * WHOIS still apply; the customer answer cache is neither read nor written.
 */
final readonly class LookupProbe
{
    public function __construct(
        private ?DnsProbe $dns,
        private RdapAvailability $rdap,
        private WhoisAvailability $whois,
    ) {
    }

    public function dns(string $domain): LookupOutcome
    {
        if ($this->dns === null) {
            return new LookupOutcome('dns', 'not_used', reason: 'dns.not_set_up');
        }
        $start = hrtime(true);
        $taken = $this->dns->hasNameservers($domain);

        return new LookupOutcome('dns', $taken ? 'taken' : 'unknown', reason: $taken ? null : 'dns.no_ns', milliseconds: LookupOutcome::since($start));
    }

    /**
     * One bulk registrar call for up to 6 names.
     *
     * @param list<string> $domains
     * @return array<string, LookupOutcome>
     */
    public function registrar(?AvailabilityChecker $checker, array $domains): array
    {
        $outcomes = [];
        if ($checker === null) {
            foreach ($domains as $domain) {
                $outcomes[$domain] = new LookupOutcome('registrar', 'not_used', reason: 'registrar.not_connected');
            }

            return $outcomes;
        }
        $start = hrtime(true);
        $call = 'answered';
        $answers = [];
        try {
            $answers = $checker->checkAvailability(array_slice($domains, 0, RegistrarCheckWorker::REGISTRAR_BATCH));
        } catch (RegistrarUnavailable $e) {
            $call = $e->reason;
        } catch (\InvalidArgumentException) {
            $call = 'malformed';
        }
        $ms = LookupOutcome::since($start);
        foreach ($domains as $domain) {
            $o = RegistrarCheckWorker::registrarOutcome($answers[$domain] ?? null, $call);
            $outcomes[$domain] = new LookupOutcome('registrar', $o->status, null, $o->reason, $ms);
        }

        return $outcomes;
    }

    public function rdap(string $domain): LookupOutcome
    {
        return $this->rdap->lookup($domain, false);
    }

    public function whois(string $domain, LookupSettings $settings, bool $keepReply = false): LookupOutcome
    {
        return $this->whois->lookup($domain, $settings->whoisServer, $settings->whoisPhrase, $keepReply);
    }
}
