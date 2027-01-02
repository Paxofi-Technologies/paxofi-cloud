<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\DuplicateHostingPlan;
use PaxofiCloud\Application\Contracts\HostingPlanStore;
use PaxofiCloud\Application\Hosting\HostingPlan;
use PaxofiCloud\Application\Hosting\HostingPlanDraft;
use PaxofiCloud\Domain\Catalogue\DatedPrice;
use PaxofiCloud\Domain\Catalogue\PlanDefinition;
use PaxofiCloud\Domain\Catalogue\PlanState;
use PaxofiCloud\Domain\Catalogue\ProductKind;

final class InMemoryHostingPlans implements HostingPlanStore
{
    /** @var array<string, HostingPlan> */
    public array $plans = [];
    private int $version = 0;

    public function all(): array
    {
        return array_values($this->plans);
    }

    public function find(string $id): ?HostingPlan
    {
        return $this->plans[$id] ?? null;
    }

    public function create(string $slug, HostingPlanDraft $draft, \DateTimeImmutable $at): string
    {
        foreach ($this->plans as $plan) {
            if ($plan->definition->slug === $slug) {
                throw new DuplicateHostingPlan();
            }
        }
        $id = str_pad((string) (count($this->plans) + 1), 32, '0', STR_PAD_LEFT);
        $this->put($id, $slug, PlanState::Draft, $draft, $at);

        return $id;
    }

    public function change(string $id, string $version, HostingPlanDraft $draft, \DateTimeImmutable $at): ?int
    {
        $plan = $this->plans[$id];
        if ($plan->version !== $version) {
            return null;
        }
        $this->put($id, $plan->definition->slug, $plan->definition->state, $draft, $at);

        return 1;
    }

    public function move(string $id, string $version, PlanState $to, \DateTimeImmutable $at): bool
    {
        $plan = $this->plans[$id];
        if ($plan->version !== $version) {
            return false;
        }
        $d = $plan->definition;
        $this->plans[$id] = new HostingPlan(new PlanDefinition($d->id, $d->slug, $d->kind, $d->name, $d->description, $to, $d->cycles, $d->prices, [], $d->label), $plan->package, $plan->costs, 'v' . ++$this->version);

        return true;
    }

    public function reorder(array $from, array $to): bool
    {
        $live = array_keys(array_filter($this->plans, static fn (HostingPlan $p): bool => $p->definition->state !== PlanState::Retired));
        if (array_map(strval(...), $live) !== $from) {
            return false;
        }
        $plans = [];
        foreach ($to as $id) {
            $plans[$id] = $this->plans[$id];
        }
        $this->plans = $plans + $this->plans;

        return true;
    }

    private function put(string $id, string $slug, PlanState $state, HostingPlanDraft $draft, \DateTimeImmutable $at): void
    {
        $cycles = [];
        $prices = [];
        $costs = [];
        foreach ($draft->cycles as $row) {
            $cycles[] = $row['cycle'];
            $costs[$row['cycle']->value] = $row['cost'];
            foreach ($row['prices'] as $price) {
                $prices[] = new DatedPrice($row['cycle'], $price['first'], $price['renewal'], $at);
            }
        }
        $this->plans[$id] = new HostingPlan(new PlanDefinition($id, $slug, ProductKind::Hosting, $draft->name, $draft->description, $state, $cycles, $prices, [], $draft->label), $draft->package, $costs, 'v' . ++$this->version);
    }
}
