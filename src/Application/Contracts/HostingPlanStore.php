<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\HostingPlan;
use PaxofiCloud\Application\Hosting\HostingPlanDraft;
use PaxofiCloud\Domain\Catalogue\PlanState;

/**
 * Hosting plans with what only staff may see: the WHM package and our cost
 * (THREAT-MODEL-HOSTING.md HO-1). Prices and costs are append-only: a change
 * adds a row from now, and only where the amount differs.
 */
interface HostingPlanStore
{
    /** @return list<HostingPlan> in display order, in any state */
    public function all(): array;

    public function find(string $id): ?HostingPlan;

    /**
     * @return string the new plan's ID
     * @throws DuplicateHostingPlan when the web address is taken
     */
    public function create(string $slug, HostingPlanDraft $draft, \DateTimeImmutable $at): string;

    /** Number of price and cost rows added, or null when the plan is no longer at $version. */
    public function change(string $id, string $version, HostingPlanDraft $draft, \DateTimeImmutable $at): ?int;

    /** False when the plan is no longer at $version. */
    public function move(string $id, string $version, PlanState $to, \DateTimeImmutable $at): bool;

    /**
     * Puts the plans that are not retired in a new display order (HO-97).
     *
     * @param list<string> $from every such plan's ID, in the order the change was made from
     * @param list<string> $to the same IDs in the new order
     * @return bool false when $from is no longer the order, or no longer all the plans
     */
    public function reorder(array $from, array $to): bool;
}
