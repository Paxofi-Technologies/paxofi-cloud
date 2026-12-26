<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Catalogue\PlanDefinition;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Money\Money;

/** A hosting plan as staff see it (HO-1). */
final readonly class HostingPlan
{
    public const string NO_PRICES = 'prices_incomplete';
    public const string NO_COST = 'cost_missing';
    public const string NO_OPEN_SERVER = 'no_open_server';
    public const string PACKAGE_MISSING = 'package_missing';

    /**
     * @param array<string, Money> $costs our cost now, by billing cycle
     * @param string $version changes with every save, so a stale form is refused
     */
    public function __construct(public PlanDefinition $definition, public string $package, public array $costs, public string $version)
    {
    }

    /**
     * What still stops the plan from being active (HO-1): it needs every
     * price, a cost per cycle, and a package that every open server offers.
     *
     * @param list<HostingServer> $servers
     * @return list<string>
     */
    public function missing(array $servers, \DateTimeImmutable $at): array
    {
        $missing = [];
        if (!$this->definition->isFullyPriced($at)) {
            $missing[] = self::NO_PRICES;
        }
        foreach ($this->definition->cycles as $cycle) {
            if (!isset($this->costs[$cycle->value])) {
                $missing[] = self::NO_COST;
                break;
            }
        }
        $problem = self::packageProblem($this->package, $servers);
        if ($problem !== null) {
            $missing[] = $problem;
        }

        return $missing;
    }

    /** @param list<HostingServer> $servers */
    public static function packageProblem(string $package, array $servers): ?string
    {
        $open = array_filter($servers, static fn (HostingServer $s): bool => $s->state === ServerState::Open);
        if ($open === []) {
            return self::NO_OPEN_SERVER;
        }
        foreach ($open as $server) {
            if (!$server->offers($package)) {
                return self::PACKAGE_MISSING;
            }
        }

        return null;
    }
}
