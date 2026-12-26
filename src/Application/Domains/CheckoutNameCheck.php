<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DnsProbe;
use PaxofiCloud\Application\Contracts\DomainSearchSettingsStore;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Provisioning\Registration\FailoverRules;
use PaxofiCloud\Application\Provisioning\Registration\OperationCircuit;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;

/**
 * Answers a checkout's names in the provider worker, also while
 * DomainNameAPI is down (THREAT-MODEL-COMMERCE.md CD-31). Only a registrar
 * may say a name is available: DNS, RDAP and WHOIS may only say taken. A
 * name the default check did not answer goes to the backups that could
 * register it at the quoted price, one name and one backup at a time.
 * go54 is asked for Nigerian names only (CD-31 (3b)). Results count only
 * towards checkout's own breakers. Names are not logged.
 *
 * @phpstan-type NameAnswer array{status: string, premium: bool}
 */
final readonly class CheckoutNameCheck
{
    /** No registrar can take this name until the default check is back. */
    public const string TRY_LATER = 'try_later';
    public const string OPERATION = 'checkout';
    public const int BUDGET_MS = 20_000;
    public const int REMEMBER_SECONDS = 120;

    /** @param array<string, AvailabilityChecker> $backups registrar => its own check (PV-378) */
    public function __construct(
        private ?AvailabilityChecker $default,
        private array $backups,
        private ExtensionQuotes $quotes,
        private FailoverRules $rules,
        private ProviderCircuit $circuit,
        private RedisClient $redis,
        private Clock $clock,
        private ?DnsProbe $dns = null,
        private ?RdapAvailability $rdap = null,
        private ?WhoisAvailability $whois = null,
        private ?DomainSearchSettingsStore $lookups = null,
        private ?RegistrarCheckHealth $health = null,
        private int $budgetMs = self::BUDGET_MS,
    ) {
    }

    /**
     * @param list<string> $domains
     * @return array<string, NameAnswer> every name asked about
     */
    public function check(array $domains, Currency $currency): array
    {
        $deadline = hrtime(true) + $this->budgetMs * 1_000_000;
        /** @var array<string, AvailabilityAnswer> $answers definite answers only */
        $answers = [];
        foreach ($domains as $domain) {
            if ($this->dns === null || hrtime(true) >= $deadline) {
                break;
            }
            if ($this->dns->hasNameservers($domain)) {
                $answers[$domain] = new AvailabilityAnswer('taken');
            }
        }
        [$byDefault, $replied] = $this->askDefault(array_values(array_diff($domains, array_keys($answers))), $deadline);
        $answers += $byDefault;

        $tryLater = [];
        $failed = [];
        foreach (array_diff($domains, array_keys($answers)) as $domain) {
            $backups = $this->deliverable($domain, $currency);
            $answer = $this->askBackups($domain, $backups, $failed, $deadline);
            if ($answer !== null) {
                $answers[$domain] = $answer;
            } elseif (!in_array($domain, $replied, true) && array_diff($backups, array_keys($failed)) === []) {
                $tryLater[$domain] = true;
            }
        }
        $answers += $this->takenElsewhere(array_values(array_diff($domains, array_keys($answers))), $deadline);

        $out = [];
        foreach ($domains as $domain) {
            $answer = $answers[$domain] ?? null;
            $out[$domain] = match (true) {
                $answer !== null => ['status' => $answer->status, 'premium' => $answer->premium],
                isset($tryLater[$domain]) => ['status' => self::TRY_LATER, 'premium' => false],
                default => ['status' => 'unknown', 'premium' => false],
            };
        }

        return $out;
    }

    /**
     * CD-31 (2): the default check, at most 6 names a call; it is not asked again after a failure.
     *
     * @param list<string> $domains
     * @return array{0: array<string, AvailabilityAnswer>, 1: list<string>} definite answers, and every name it replied about
     */
    private function askDefault(array $domains, int $deadline): array
    {
        $registrar = RoutedAvailabilityChecker::DEFAULT_CHECK;
        $answers = [];
        $replied = [];
        $outcome = $this->default === null ? 'not_connected' : null;
        if ($this->default !== null && $this->usable($registrar)) {
            foreach (array_chunk($domains, RegistrarCheckWorker::REGISTRAR_BATCH) as $batch) {
                if (hrtime(true) >= $deadline || $this->circuit->wait(self::key($registrar)) > 0) {
                    break;
                }
                $reply = $this->ask($this->default, $registrar, $batch);
                if (is_string($reply)) {
                    $outcome = $reply;
                    break;
                }
                $outcome = 'answered';
                foreach ($reply as $domain => $answer) {
                    if ($answer->failure === null) {
                        $replied[] = $domain;
                    }
                    if ($answer->status !== 'unknown') {
                        $answers[$domain] = $answer;
                    }
                }
            }
        }
        if ($outcome !== null && $domains !== []) {
            $this->health?->record($outcome, count($domains), count($answers), $this->clock->now());
        }

        return [$answers, $replied];
    }

    /**
     * CD-31 (3): the backups with a check of their own that could register this name at the quoted price.
     *
     * @return list<string>
     */
    private function deliverable(string $domain, Currency $currency): array
    {
        $tld = explode('.', $domain, 2)[1] ?? '';
        $quote = $this->quotes->checkoutQuote($tld);
        $price = $quote?->register($currency);
        if ($quote === null || $price === null) {
            return [];
        }
        $out = [];
        // The order would start at the quote's registrar; it needs no move, only to be up.
        if ($this->canCheck($quote->registrar, $tld) && $this->usable($quote->registrar)
            && $this->circuit->state($quote->registrar . '-' . OperationCircuit::REGISTER) !== CircuitState::Open) {
            $out[] = $quote->registrar;
        }
        foreach (RegistrarChoice::RANKING as $candidate) {
            if (
                $candidate !== $quote->registrar
                && $this->canCheck($candidate, $tld)
                && (new OperationCircuit($this->circuit, OperationCircuit::CHECK))->state($candidate) === CircuitState::Closed
                && $this->rules->costAt($candidate, $tld, $quote->privacyOffered, $currency, $price) !== null
            ) {
                $out[] = $candidate;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $backups
     * @param array<string, true> $failed backups that failed in this job, not asked again
     */
    private function askBackups(string $domain, array $backups, array &$failed, int $deadline): ?AvailabilityAnswer
    {
        foreach ($backups as $registrar) {
            $known = $this->remembered($registrar, $domain);
            if ($known !== null) {
                return $known;
            }
            if (isset($failed[$registrar]) || hrtime(true) >= $deadline) {
                continue;
            }
            if ($this->circuit->wait(self::key($registrar)) > 0) {
                $failed[$registrar] = true;
                continue;
            }
            $reply = $this->ask($this->backups[$registrar], $registrar, [$domain]);
            if (is_string($reply)) {
                $failed[$registrar] = true;
                continue;
            }
            $answer = $reply[$domain] ?? null;
            if ($answer !== null && $answer->status !== 'unknown') {
                $this->redis->setEx(self::rememberKey($registrar, $domain), self::REMEMBER_SECONDS, $answer->premium ? 'premium' : $answer->status);

                return $answer;
            }
        }

        return null;
    }

    /**
     * One call, counted towards checkout's own breaker only (CD-31 (5)).
     *
     * @param list<string> $domains
     * @return array<string, AvailabilityAnswer>|string the answers for the names asked, or the fixed failure code
     */
    private function ask(AvailabilityChecker $checker, string $registrar, array $domains): array|string
    {
        try {
            $answers = array_intersect_key($checker->checkAvailability($domains), array_flip($domains));
        } catch (RegistrarUnavailable $e) {
            $code = match ($e->reason) {
                'transport' => 'transport',
                'provider_error' => 'registrar_error',
                'rate_limited' => 'rate_limited',
                'malformed' => 'reply_unreadable',
                default => null,
            };
            // PV-290: a credential problem is not an outage.
            if ($code !== null) {
                $this->circuit->record(self::key($registrar), JobOutcome::retry($code));
            }

            return $e->reason;
        } catch (\InvalidArgumentException) {
            return 'malformed';
        }
        $this->circuit->record(self::key($registrar), JobOutcome::succeeded());

        return $answers;
    }

    /**
     * CD-31 (1): public lookups may only say taken here; anything else stays unanswered.
     *
     * @param list<string> $domains
     * @return array<string, AvailabilityAnswer>
     */
    private function takenElsewhere(array $domains, int $deadline): array
    {
        $settings = $domains === [] ? [] : ($this->lookups?->lookups() ?? []);
        $taken = [];
        foreach ($domains as $domain) {
            $own = $settings[explode('.', $domain, 2)[1] ?? ''] ?? null;
            foreach (['rdap', 'whois'] as $source) {
                if (isset($taken[$domain]) || hrtime(true) >= $deadline || ($own !== null && !$own->uses($source))) {
                    continue;
                }
                $result = $source === 'rdap'
                    ? $this->rdap?->lookup($domain)
                    : $this->whois?->lookup($domain, $own?->whoisServer, $own?->whoisPhrase);
                if ($result?->status === 'taken') {
                    $taken[$domain] = new AvailabilityAnswer('taken');
                }
            }
        }

        return $taken;
    }

    /** CD-31 (3b): go54's lookup cannot say premium, so it is used only where go54 is the only seller (GO-13). */
    private function canCheck(string $registrar, string $tld): bool
    {
        return isset($this->backups[$registrar]) && ($registrar !== 'go54' || RegistrarChoice::onlyRegistrar($tld) === 'go54');
    }

    /** Not known to be down: its shared and check breakers are read, never claimed (PV-375). */
    private function usable(string $registrar): bool
    {
        return (new OperationCircuit($this->circuit, OperationCircuit::CHECK))->state($registrar) !== CircuitState::Open;
    }

    /** CD-31 (6): a backup's recent answer, so a retry of a large cart carries on. */
    private function remembered(string $registrar, string $domain): ?AvailabilityAnswer
    {
        return match ($this->redis->get(self::rememberKey($registrar, $domain))) {
            'available' => new AvailabilityAnswer('available'),
            'premium' => new AvailabilityAnswer('available', true),
            'taken' => new AvailabilityAnswer('taken'),
            'unavailable' => new AvailabilityAnswer('unavailable'),
            default => null,
        };
    }

    private static function rememberKey(string $registrar, string $domain): string
    {
        return 'pc:checkout:name:' . hash('sha256', $registrar . '|' . $domain);
    }

    private static function key(string $registrar): string
    {
        return $registrar . '-' . self::OPERATION;
    }
}
