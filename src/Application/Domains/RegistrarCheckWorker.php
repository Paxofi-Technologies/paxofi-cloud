<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Contracts\DnsProbe;
use PaxofiCloud\Application\Contracts\DomainSearchSettingsStore;
use PaxofiCloud\Application\Contracts\ExtensionSettingsStore;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Extensions\ExtensionPrices;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldName;

/**
 * The worker side of the availability check (DS-13, DS-14, DS-24): takes
 * queued jobs and answers each name from the first conclusive source:
 *  1. DNS: a name with NS records is taken (no call to anyone else);
 *  2. the registrar (DomainNameAPI, bulk calls of 6), searched names first:
 *     authoritative, and the only source of premium and reserved; then
 *     the first 12 name ideas (DS-35), only with 6 s of budget left and
 *     under a shared cap of 300 idea batches an hour;
 *  3. RDAP, then port-43 WHOIS, for names still unknown, searched names
 *     before name ideas.
 * Staff may limit an extension to one source (DS-14); DNS still runs for
 * every name because it can only ever say taken.
 * Each job has a 14 s budget (the page waits 20 s) and a run stops taking
 * jobs after 15 s, so other worker tasks never wait long. Checkout jobs have
 * their own, stricter rules: CheckoutNameCheck (commerce CD-31).
 * A premium name with a price gets our selling price from the same markup,
 * rounding and floor as everything else. Any failure answers `unknown`,
 * never available. Names are not logged.
 */
final readonly class RegistrarCheckWorker
{
    public const int MAX_JOBS_PER_RUN = 10;
    /** Time for one job; the page polls for 20 s. */
    public const int JOB_BUDGET_MS = 14_000;
    /** A run stops taking new jobs after this. */
    public const int RUN_BUDGET_MS = 15_000;
    /** DomainNameAPI's bulk search takes at most 6 names per call. */
    public const int REGISTRAR_BATCH = 6;
    /** DS-35: name ideas sent to the registrar per job, in the server's order. */
    public const int IDEAS_TO_REGISTRAR = 12;
    /** DS-35: an idea batch starts only with this much of the job budget left. */
    public const int IDEA_MIN_REMAINING_MS = 6_000;
    /** DS-35: idea batches an hour, all customers together. */
    public const int IDEA_BATCHES_PER_HOUR = 300;
    public const string IDEA_LIMIT_KEY = 'regcheck:ideas:hour';

    /**
     * @param \Closure(): ?AvailabilityChecker $checker null while the registrar is not connected
     * @param (\Closure(): CheckoutNameCheck)|null $checkout answers checkout jobs (CD-31); without it they are unknown
     */
    public function __construct(
        private RedisClient $redis,
        private \Closure $checker,
        private ExtensionSettingsStore $settings,
        private FxRateStore $rates,
        private ?RegistrarCheckHealth $health = null,
        private ?Clock $clock = null,
        private ?DnsProbe $dns = null,
        private ?WhoisAvailability $whois = null,
        private ?RdapAvailability $rdap = null,
        private ?DomainSearchSettingsStore $lookups = null,
        private ?LookupHealth $lookupHealth = null,
        private ?RateLimiter $ideaLimiter = null,
        private ?\Closure $checkout = null,
    ) {
    }

    /** @return int jobs answered */
    public function runOnce(): int
    {
        $handled = 0;
        $checker = null;
        $loaded = false;
        $checkout = null;
        $runDeadline = hrtime(true) + self::RUN_BUDGET_MS * 1_000_000;
        while ($handled < self::MAX_JOBS_PER_RUN && hrtime(true) < $runDeadline) {
            $id = $this->redis->popRight(RegistrarCheck::QUEUE);
            if ($id === null) {
                break;
            }
            if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
                continue;
            }
            $raw = $this->redis->get(RegistrarCheck::jobKey($id));
            $this->redis->delete(RegistrarCheck::jobKey($id));
            $order = self::decodeCheckout($raw);
            if ($order !== null) {
                $checkout ??= $this->checkout === null ? null : ($this->checkout)();
                $rows = [];
                foreach ($checkout?->check($order[0], $order[1]) ?? array_fill_keys($order[0], ['status' => 'unknown', 'premium' => false]) as $domain => $answer) {
                    $rows[] = ['domain' => (string) $domain, 'status' => $answer['status'], 'premium' => $answer['premium'], 'register' => null];
                }
                $this->redis->setEx(RegistrarCheck::resultKey($id), RegistrarCheck::TTL_SECONDS, json_encode($rows, JSON_THROW_ON_ERROR));
                $handled++;
                continue;
            }
            [$domains, $ideas] = self::decodeJob($raw);
            if ($domains === []) {
                continue;
            }
            $deadline = hrtime(true) + self::JOB_BUDGET_MS * 1_000_000;
            $all = [...$domains, ...$ideas];
            // DS-14: each extension's lookup mode, fixed WHOIS server and phrase (auto when none is set).
            $settings = $this->lookups?->lookups() ?? [];
            $lookup = static function (string $domain) use ($settings): LookupSettings {
                $tld = explode('.', $domain, 2)[1] ?? '';

                return $settings[$tld] ?? new LookupSettings($tld === '' ? 'invalid' : $tld);
            };
            if (!$loaded) {
                $loaded = true;
                $checker = ($this->checker)();
            }
            $answers = [];
            /** @var list<array{0: string, 1: LookupOutcome}> $seen health entries (DS-29): extension and outcome, never the name */
            $seen = [];
            $tldOf = static fn (string $domain): string => explode('.', $domain, 2)[1] ?? '';
            foreach ($all as $domain) {
                if (hrtime(true) >= $deadline || $this->dns === null) {
                    break;
                }
                $taken = $this->dns->hasNameservers($domain);
                $seen[] = [$tldOf($domain), new LookupOutcome('dns', $taken ? 'taken' : 'unknown', reason: $taken ? null : 'dns.no_ns')];
                if ($taken) {
                    $answers[$domain] = new AvailabilityAnswer('taken');
                }
            }
            $dnsTaken = array_keys($answers);
            $searched = self::openForRegistrar($domains, $dnsTaken, $lookup);
            // DS-35: the first ideas too, so a premium idea shows as premium; never without a cap.
            $ideaNames = $this->ideaLimiter === null ? [] : array_slice(self::openForRegistrar($ideas, $dnsTaken, $lookup), 0, self::IDEAS_TO_REGISTRAR);
            /** @var list<array{0: list<string>, 1: bool}> $batches names, and whether they are ideas */
            $batches = [
                ...array_map(static fn (array $b): array => [$b, false], array_chunk($searched, self::REGISTRAR_BATCH)),
                ...array_map(static fn (array $b): array => [$b, true], array_chunk($ideaNames, self::REGISTRAR_BATCH)),
            ];
            // Searched names count as asked even when time ran out (shown as "no answer"); ideas only when sent.
            $toRegistrar = $searched;
            if ($checker !== null && $batches !== []) {
                $outcome = 'answered';
                $answered = [];
                foreach ($batches as [$batch, $isIdeas]) {
                    if (hrtime(true) >= $deadline) {
                        break;
                    }
                    if ($isIdeas) {
                        if ($this->ideaLimiter === null || $deadline - hrtime(true) < self::IDEA_MIN_REMAINING_MS * 1_000_000
                            || $this->ideaLimiter->hit(self::IDEA_LIMIT_KEY, self::IDEA_BATCHES_PER_HOUR, 3600) > 0) {
                            break;
                        }
                        $toRegistrar = [...$toRegistrar, ...$batch];
                    }
                    try {
                        $answered += array_intersect_key($checker->checkAvailability($batch), array_flip($batch));
                    } catch (RegistrarUnavailable $e) {
                        $outcome = $e->reason;
                        break;
                    } catch (\InvalidArgumentException) {
                        $outcome = 'malformed';
                        break;
                    }
                }
                // GO-15: a registrar that failed while another answered still names its failure.
                $failures = array_values(array_filter(array_map(static fn (AvailabilityAnswer $a): ?string => $a->failure, $answered)));
                if ($this->health !== null && $this->clock !== null) {
                    $shown = $outcome === 'answered' && $failures !== [] ? $failures[0] : $outcome;
                    $this->health->record($shown, count($toRegistrar), count($answered) - count($failures), $this->clock->now());
                }
                foreach ($toRegistrar as $domain) {
                    $seen[] = [$tldOf($domain), self::registrarOutcome($answered[$domain] ?? null, $outcome)];
                }
                $answers += $answered;
            } elseif ($this->health !== null && $this->clock !== null && $searched !== []) {
                $this->health->record('not_connected', count($searched), 0, $this->clock->now());
            }
            foreach (['rdap', 'whois'] as $source) {
                foreach ($all as $domain) {
                    $current = $answers[$domain] ?? null;
                    $settingsFor = $lookup($domain);
                    if (($current !== null && $current->status !== 'unknown') || hrtime(true) >= $deadline || !$settingsFor->uses($source)) {
                        continue;
                    }
                    $result = match ($source) {
                        'rdap' => $this->rdap?->lookup($domain),
                        'whois' => $this->whois?->lookup($domain, $settingsFor->whoisServer, $settingsFor->whoisPhrase),
                    };
                    if ($result === null) {
                        continue;
                    }
                    $seen[] = [$tldOf($domain), $result];
                    if ($result->status === 'available' || $result->status === 'taken') {
                        $answers[$domain] = new AvailabilityAnswer($result->status);
                    }
                }
            }
            if ($this->lookupHealth !== null && $this->clock !== null) {
                $this->lookupHealth->record($seen, $this->clock->now());
            }
            $domains = $all;
            $results = [];
            foreach ($domains as $domain) {
                $results[] = $this->result($domain, $answers[$domain] ?? AvailabilityAnswer::unknown());
            }
            $this->redis->setEx(RegistrarCheck::resultKey($id), RegistrarCheck::TTL_SECONDS, json_encode($results, JSON_THROW_ON_ERROR));
            $handled++;
        }

        return $handled;
    }

    /**
     * Names not already answered by DNS, in extensions whose lookup mode uses the registrar (DS-14).
     *
     * @param list<string> $names
     * @param list<string> $answered
     * @param \Closure(string): LookupSettings $lookup
     * @return list<string>
     */
    private static function openForRegistrar(array $names, array $answered, \Closure $lookup): array
    {
        $out = [];
        foreach ($names as $name) {
            if (!in_array($name, $answered, true) && $lookup($name)->uses('registrar')) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /** One registrar answer as a lookup outcome (DS-29); a failed call names its reason. */
    public static function registrarOutcome(?AvailabilityAnswer $answer, string $callOutcome): LookupOutcome
    {
        if ($answer === null || $answer->status === 'unknown') {
            $reason = match (true) {
                $answer?->failure !== null => 'registrar.' . $answer->failure,
                $callOutcome === 'answered' => 'registrar.no_answer',
                default => 'registrar.' . $callOutcome,
            };

            return new LookupOutcome('registrar', 'unknown', reason: $reason);
        }

        $status = match ($answer->status) {
            'available' => 'available',
            'taken' => 'taken',
            default => 'unavailable',
        };

        return new LookupOutcome('registrar', $status, reason: $answer->premium ? 'registrar.premium' : null);
    }

    /**
     * CD-31: a checkout job is {"checkout": [...], "currency": "NGN"}; null for any other job.
     *
     * @return array{0: list<string>, 1: Currency}|null
     */
    private static function decodeCheckout(?string $raw): ?array
    {
        $job = is_string($raw) ? json_decode($raw, true) : null;
        $names = is_array($job) ? ($job['checkout'] ?? null) : null;
        $currency = is_array($job) && is_string($job['currency'] ?? null) ? Currency::tryFrom($job['currency']) : null;
        if (!is_array($names) || $currency === null || count($names) > RegistrarCheck::MAX_DOMAINS) {
            return null;
        }
        $names = array_values(array_filter($names, 'is_string'));

        return $names === [] ? null : [$names, $currency];
    }

    /**
     * A job is {"domains": [...], "ideas": [...]}.
     *
     * @return array{0: list<string>, 1: list<string>} empty names when the job is malformed
     */
    private static function decodeJob(?string $raw): array
    {
        $job = is_string($raw) ? json_decode($raw, true) : null;
        $domains = is_array($job) ? ($job['domains'] ?? null) : null;
        $ideas = is_array($job) ? ($job['ideas'] ?? []) : null;
        if (!is_array($domains) || !array_is_list($domains) || $domains === [] || count($domains) > RegistrarCheck::MAX_DOMAINS
            || !is_array($ideas) || !array_is_list($ideas) || count($ideas) > RegistrarCheck::MAX_IDEAS) {
            return [[], []];
        }

        return [array_values(array_filter($domains, 'is_string')), array_values(array_filter($ideas, 'is_string'))];
    }

    /** @return array{domain: string, status: string, premium: bool, register: ?array{usd: int, ngn: ?int}} */
    private function result(string $domain, AvailabilityAnswer $answer): array
    {
        $register = null;
        if ($answer->premium && $answer->premiumCost !== null) {
            $pricing = $this->settings->pricing();
            $rates = $this->rates->latestAccepted();
            $tld = explode('.', $domain, 2)[1] ?? '';
            if ($pricing !== null && $rates !== null && $tld !== '') {
                $cost = new TldCost(new TldName($tld), $answer->premiumCost, $answer->premiumCost, null, null, 1, 1, 'premium');
                $prices = ExtensionPrices::for($cost, $pricing, $rates->rates);
                if ($prices->usd['register'] !== null) {
                    $register = ['usd' => $prices->usd['register'], 'ngn' => $prices->ngn['register']];
                }
            }
        }

        return ['domain' => $domain, 'status' => $answer->status, 'premium' => $answer->premium, 'register' => $register];
    }
}
