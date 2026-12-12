<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;

/**
 * Sends each name to the registrar allowed to sell it (THREAT-MODEL-DOMAIN-PRICING.md
 * GO-14): an extension with one allowed registrar (GO-13, Nigerian
 * extensions → go54) goes only to that registrar's check; every other name
 * goes to the default check (DomainNameAPI). A registrar that is not
 * connected leaves its names unanswered. One failing registrar does not
 * discard the other's answers; its own names then get an unknown answer
 * carrying the fixed failure code, so the failure stays visible (GO-15). If
 * every call failed, the first failure is thrown.
 */
final readonly class RoutedAvailabilityChecker implements AvailabilityChecker
{
    /** @param array<string, AvailabilityChecker> $only registrar name => its check, for extensions with one allowed registrar */
    public function __construct(private ?AvailabilityChecker $default, private array $only)
    {
    }

    public function checkAvailability(array $domains): array
    {
        if ($domains === []) {
            throw new \InvalidArgumentException('Ask about at least one domain.');
        }
        /** @var array<string, list<string>> $groups route => names; '' is the default check */
        $groups = [];
        foreach ($domains as $domain) {
            $only = RegistrarChoice::onlyRegistrar(explode('.', $domain, 2)[1] ?? '');
            $groups[$only ?? ''][] = $domain;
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
                $answers += $checker->checkAvailability($names);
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
}
