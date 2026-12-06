<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Contracts\DnsProbe;
use PaxofiCloud\Application\Contracts\DomainLookup;
use PaxofiCloud\Application\Contracts\RdapDirectory;
use PaxofiCloud\Application\Contracts\WhoisLookup;
use PaxofiCloud\Application\Domains\LookupProbe;
use PaxofiCloud\Application\Domains\RdapAvailability;
use PaxofiCloud\Application\Domains\WhoisAvailability;
use PaxofiCloud\Application\Domains\WhoisServerDirectory;
use PaxofiCloud\Application\Domains\WhoisUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;

/**
 * Scripted DNS, RDAP, WHOIS and registrar answers for the lookup tools
 * (THREAT-MODEL-DOMAIN-SEARCH.md DS-28, DS-31). Every name asked is kept in
 * $asked as "source name". RDAP servers exist for `com` and `ng`; IANA
 * names `whois.nic.<zone>` for every zone except `zz`.
 */
final class ScriptedLookups
{
    /** @var list<string> */
    public array $asked = [];

    /**
     * @param list<string> $withNameservers
     * @param array<string, string> $rdap name => available|taken|unknown
     * @param array<string, string> $whois name => reply, or a WhoisUnavailable code
     * @param array<string, string>|null $registrar name => status; null: not connected
     */
    public function __construct(
        public array $withNameservers = [],
        public array $rdap = [],
        public array $whois = [],
        public ?array $registrar = null,
        public ?string $registrarFailure = null,
        public InMemoryRedis $redis = new InMemoryRedis(),
        public ScriptedRateLimiter $limiter = new ScriptedRateLimiter(),
    ) {
    }

    public function probe(): LookupProbe
    {
        return new LookupProbe($this->dns(), $this->rdapAvailability(), $this->whoisAvailability());
    }

    public function dns(): DnsProbe
    {
        return new class ($this) implements DnsProbe {
            public function __construct(private ScriptedLookups $s)
            {
            }

            public function hasNameservers(string $domain): bool
            {
                $this->s->asked[] = 'dns ' . $domain;

                return in_array($domain, $this->s->withNameservers, true);
            }
        };
    }

    public function rdapAvailability(): RdapAvailability
    {
        $directory = new class implements RdapDirectory {
            public function serverFor(string $tld): ?string
            {
                return ['com' => 'https://rdap.verisign.com/com/v1', 'ng' => 'https://rdap.nic.net.ng'][$tld] ?? null;
            }
        };
        $lookup = new class ($this) implements DomainLookup {
            public function __construct(private ScriptedLookups $s)
            {
            }

            public function check(string $domain, string $server): string
            {
                $this->s->asked[] = 'rdap ' . $domain;
                $status = $this->s->rdap[$domain] ?? 'unknown';

                return in_array($status, ['available', 'taken'], true) ? $status : 'unknown';
            }
        };

        return new RdapAvailability($directory, $lookup, $this->redis, $this->limiter);
    }

    public function whoisAvailability(): WhoisAvailability
    {
        $whois = new class ($this) implements WhoisLookup {
            public function __construct(private ScriptedLookups $s)
            {
            }

            public function query(string $server, string $query): string
            {
                if ($server === WhoisServerDirectory::IANA) {
                    return $query === 'zz' ? "domain: ZZ\n" : "refer: whois.nic.{$query}\n";
                }
                $this->s->asked[] = 'whois ' . $query;
                $reply = $this->s->whois[$query] ?? WhoisUnavailable::TIMEOUT;
                if (str_starts_with($reply, 'whois.')) {
                    throw new WhoisUnavailable($reply);
                }

                return $reply;
            }
        };

        return new WhoisAvailability($whois, new WhoisServerDirectory($whois, $this->redis, $this->limiter), $this->limiter);
    }

    /** @return \Closure(): ?AvailabilityChecker */
    public function checker(): \Closure
    {
        if ($this->registrar === null) {
            return static fn (): ?AvailabilityChecker => null;
        }
        $checker = new class ($this) implements AvailabilityChecker {
            public function __construct(private ScriptedLookups $s)
            {
            }

            public function checkAvailability(array $domains): array
            {
                $this->s->asked[] = 'registrar ' . implode(',', $domains);
                if ($this->s->registrarFailure !== null) {
                    throw new RegistrarUnavailable($this->s->registrarFailure);
                }
                $answers = [];
                foreach ($domains as $domain) {
                    if (isset($this->s->registrar[$domain])) {
                        $answers[$domain] = new AvailabilityAnswer($this->s->registrar[$domain]);
                    }
                }

                return $answers;
            }
        };

        return static fn (): AvailabilityChecker => $checker;
    }
}
