<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;

/**
 * Sends each name to the registrar that checks availability for its zone
 * (THREAT-MODEL-DOMAIN-PRICING.md GO-16): the registrar named for the zone
 * in LOOKUP_VIA, or else the default check (DomainNameAPI). Who checks is
 * separate from who sells: Nigerian extensions are still sold through go54
 * only (GO-13), but go54 has no approved availability call, so they are
 * checked by the default until a Nigerian registrar with one is added here.
 * A registrar that is not connected leaves its names unanswered. One failing
 * registrar does not discard the other's answers; its own names then get an
 * unknown answer carrying the fixed failure code, so the failure stays
 * visible (GO-15). If every call failed, the first failure is thrown. When
 * the answering registrar is not the extension's only seller, a premium
 * price is dropped (GO-16 (3)).
 */
final readonly class RoutedAvailabilityChecker implements AvailabilityChecker
{
    /**
     * Zone (last label) => registrar whose availability check answers it. Changed only by a reviewed PR.
     * Empty: go54's approved actions have no lookup (GO-16), so `ng` goes to the default check.
     *
     * @var array<string, string>
     */
    public const array LOOKUP_VIA = [];

    /** GO-16: the registrar behind the default check, which answers every zone not in LOOKUP_VIA. */
    public const string DEFAULT_CHECK = 'domainnameapi';

    /**
     * @param array<string, AvailabilityChecker> $only registrar name => its check, for zones in the lookup table
     * @param array<string, string> $lookupVia zone => registrar; tests pass their own
     */
    public function __construct(private ?AvailabilityChecker $default, private array $only, private array $lookupVia = self::LOOKUP_VIA)
    {
    }

    /**
     * The registrar whose check answers this name under the routing table
     * (provisioning PV-288): its breaker guards the check before registration.
     *
     * @param array<string, string> $lookupVia zone => registrar; tests pass their own
     */
    public static function checkedBy(string $domain, array $lookupVia = self::LOOKUP_VIA): string
    {
        $labels = explode('.', strtolower($domain));

        return $lookupVia[end($labels)] ?? self::DEFAULT_CHECK;
    }

    /** The registrar that checks this extension, or null for the default check. */
    public function routeFor(string $tld): ?string
    {
        $labels = explode('.', strtolower($tld));

        return $this->lookupVia[end($labels)] ?? null;
    }

    public function checkAvailability(array $domains): array
    {
        if ($domains === []) {
            throw new \InvalidArgumentException('Ask about at least one domain.');
        }
        /** @var array<string, list<string>> $groups route => names; '' is the default check */
        $groups = [];
        foreach ($domains as $domain) {
            $groups[$this->routeFor(explode('.', $domain, 2)[1] ?? '') ?? ''][] = $domain;
        }
        $answers = [];
        $failure = null;
        /** @var array<string, AvailabilityAnswer> $failed */
        $failed = [];
        $called = 0;
        foreach ($groups as $route => $names) {
            $checker = $route === '' ? $this->default : ($this->only[$route] ?? null);
            if ($checker === null) {
                continue;
            }
            $called++;
            try {
                foreach ($checker->checkAvailability($names) as $domain => $answer) {
                    $answers[$domain] ??= self::forSeller($domain, $route, $answer);
                }
            } catch (RegistrarUnavailable $e) {
                $failure ??= $e;
                foreach ($names as $name) {
                    $failed[$name] = AvailabilityAnswer::failed($e->reason);
                }
            }
        }
        if ($failure !== null && $answers === [] && $called > 0) {
            throw $failure;
        }

        return $answers + $failed;
    }

    /** GO-16 (3): another registrar's premium cost says nothing about the seller's, so it is dropped. */
    private static function forSeller(string $domain, string $route, AvailabilityAnswer $answer): AvailabilityAnswer
    {
        $seller = RegistrarChoice::onlyRegistrar(explode('.', $domain, 2)[1] ?? '');
        if ($seller === null || $seller === $route || $answer->premiumCost === null) {
            return $answer;
        }

        return new AvailabilityAnswer($answer->status, $answer->premium);
    }
}
