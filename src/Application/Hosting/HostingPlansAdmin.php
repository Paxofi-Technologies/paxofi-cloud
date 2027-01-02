<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DuplicateHostingPlan;
use PaxofiCloud\Application\Contracts\HostingPlanStore;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Catalogue\PlanState;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The admin Hosting plans page (THREAT-MODEL-HOSTING.md HO-1). `catalogue.view`
 * reads; a change needs `catalogue.manage` plus a fresh code and is audited.
 * Customers see an active plan only while "Hosting sales" lets them (HO-93,
 * HO-96), in the order staff chose (HO-97).
 */
final readonly class HostingPlansAdmin
{
    /** More than we would ever sell; it only bounds one request. */
    private const int MOST_PLANS = 200;

    public function __construct(
        private StaffAuthorizer $authorizer,
        private HostingPlanStore $plans,
        private HostingServerStore $servers,
        private HostingStepUp $stepUp,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @return array{can_manage: bool, open_servers: int, packages: list<string>, plans: list<array<string, mixed>>}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client): array
    {
        $principal = $this->authorizer->authorize($staffId, Permission::CatalogueView, $client);
        $now = $this->clock->now();
        $servers = $this->servers->all();
        $packages = [];
        foreach ($servers as $server) {
            foreach ($server->state->isRead() && $server->reading !== null ? $server->reading->packages : [] as $package) {
                $packages[$package] = true;
            }
        }
        $names = array_map(strval(...), array_keys($packages));
        sort($names);

        return [
            'can_manage' => $principal->can(Permission::CatalogueManage),
            'open_servers' => count(array_filter($servers, static fn (HostingServer $s): bool => $s->state === ServerState::Open)),
            'packages' => $names,
            'plans' => array_map(static fn (HostingPlan $plan): array => self::view($plan, $servers, $now), $this->plans->all()),
        ];
    }

    /**
     * Creates a plan as a draft, or changes one.
     *
     * @param array<array-key, mixed> $input id and version (both null for a new plan), name, description, label, package, cycles, code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function save(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::CatalogueManage, $client);
        $this->stepUp->verify($staffId, $input['code'] ?? null, $client);
        $draft = array_diff(array_keys($input), ['id', 'version', 'name', 'description', 'label', 'package', 'cycles', 'code']) === [] ? HostingPlanDraft::fromInput($input) : null;
        if ($draft === null) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }
        $now = $this->clock->now();
        if (($input['id'] ?? null) === null) {
            $slug = $draft->slug();
            if ($slug === null) {
                throw new HostingChangeRefused(HostingChangeRefused::INVALID);
            }
            try {
                $id = $this->plans->create($slug, $draft, $now);
            } catch (DuplicateHostingPlan) {
                throw new HostingChangeRefused(HostingChangeRefused::TAKEN);
            }
            $this->audit->record(AuditEventType::HOSTING_PLAN_CREATED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'plan' => $id, 'cycles' => count($draft->cycles)]);

            return;
        }

        [$plan, $version] = $this->planAt($input);
        if ($plan->definition->state === PlanState::Retired) {
            throw new HostingChangeRefused(HostingChangeRefused::RETIRED);
        }
        $problem = $plan->definition->state === PlanState::Active ? HostingPlan::packageProblem($draft->package, $this->servers->all()) : null;
        if ($problem === HostingPlan::PACKAGE_MISSING) {
            throw new HostingChangeRefused($problem);
        }
        $rows = $this->plans->change($plan->definition->id, $version, $draft, $now);
        if ($rows === null) {
            throw new HostingChangeRefused(HostingChangeRefused::CHANGED_ELSEWHERE);
        }
        $this->audit->record(AuditEventType::HOSTING_PLAN_CHANGED, AuditEvent::SUCCESS, $client, details: [
            'actor' => $staffId,
            'plan' => $plan->definition->id,
            'cycles' => count($draft->cycles),
            'new_amounts' => $rows,
            'package_changed' => $draft->package !== $plan->package,
        ]);
    }

    /**
     * @param array<array-key, mixed> $input id, version, state, code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function move(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::CatalogueManage, $client);
        $this->stepUp->verify($staffId, $input['code'] ?? null, $client);
        $to = is_string($input['state'] ?? null) ? PlanState::tryFrom($input['state']) : null;
        if ($to === null) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }
        [$plan, $version] = $this->planAt($input);
        $from = $plan->definition->state;
        if (!$from->canMoveTo($to)) {
            throw new HostingChangeRefused(HostingChangeRefused::MOVE_NOT_ALLOWED);
        }
        $now = $this->clock->now();
        if ($to === PlanState::Active) {
            $missing = $plan->missing($this->servers->all(), $now);
            if ($missing !== []) {
                throw new HostingChangeRefused($missing[0]);
            }
        }
        if (!$this->plans->move($plan->definition->id, $version, $to, $now)) {
            throw new HostingChangeRefused(HostingChangeRefused::CHANGED_ELSEWHERE);
        }
        $this->audit->record(AuditEventType::HOSTING_PLAN_MOVED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'plan' => $plan->definition->id, 'from' => $from->value, 'to' => $to->value]);
    }

    /**
     * The order customers see the plans in (HO-97).
     *
     * @param array<array-key, mixed> $input from and to (the IDs of every plan that is not retired, before and after), code
     * @throws HostingChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function reorder(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::CatalogueManage, $client);
        $this->stepUp->verify($staffId, $input['code'] ?? null, $client);
        $from = self::ids($input['from'] ?? null);
        $to = self::ids($input['to'] ?? null);
        if ($from === null || $to === null || count($from) !== count($to) || array_diff($from, $to) !== []) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }
        if (!$this->plans->reorder($from, $to)) {
            throw new HostingChangeRefused(HostingChangeRefused::CHANGED_ELSEWHERE);
        }
        $this->audit->record(AuditEventType::HOSTING_PLANS_ORDERED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'plans' => count($to), 'first' => $to[0]]);
    }

    /** @return non-empty-list<string>|null plan IDs, each once; null when the value is anything else */
    private static function ids(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > self::MOST_PLANS) {
            return null;
        }
        $ids = [];
        foreach ($value as $id) {
            if (!is_string($id) || preg_match('/^[a-z0-9]{32}$/D', $id) !== 1 || in_array($id, $ids, true)) {
                return null;
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array{HostingPlan, string}
     */
    private function planAt(array $input): array
    {
        $id = $input['id'] ?? null;
        $version = $input['version'] ?? null;
        if (!is_string($id) || preg_match('/^[a-z0-9]{32}$/D', $id) !== 1 || !is_string($version)) {
            throw new HostingChangeRefused(HostingChangeRefused::INVALID);
        }
        $plan = $this->plans->find($id);
        if ($plan === null) {
            throw new HostingChangeRefused(HostingChangeRefused::NOT_FOUND);
        }
        if ($plan->version !== $version) {
            throw new HostingChangeRefused(HostingChangeRefused::CHANGED_ELSEWHERE);
        }

        return [$plan, $version];
    }

    /**
     * @param list<HostingServer> $servers
     * @return array<string, mixed>
     */
    private static function view(HostingPlan $plan, array $servers, \DateTimeImmutable $now): array
    {
        $definition = $plan->definition;
        $cycles = [];
        foreach ($definition->cycles as $cycle) {
            $row = ['cycle' => $cycle->value, 'months' => $cycle->months()];
            foreach (Currency::cases() as $currency) {
                $price = $definition->price($cycle, $currency, $now);
                $row[strtolower($currency->value) . '_first_minor'] = $price?->firstTerm->minorUnits;
                $row[strtolower($currency->value) . '_renewal_minor'] = $price?->renewal->minorUnits;
            }
            $cost = $plan->costs[$cycle->value] ?? null;
            $cycles[] = $row + ['cost_minor' => $cost?->minorUnits, 'cost_currency' => $cost?->currency->value];
        }
        usort($cycles, static fn (array $a, array $b): int => $a['months'] <=> $b['months']);

        return [
            'id' => $definition->id,
            'version' => $plan->version,
            'slug' => $definition->slug,
            'name' => $definition->name,
            'description' => $definition->description,
            'label' => $definition->label->value,
            'state' => $definition->state->value,
            'next_states' => array_values(array_map(static fn (PlanState $s): string => $s->value, array_filter(PlanState::cases(), $definition->state->canMoveTo(...)))),
            'package' => $plan->package,
            'cycles' => $cycles,
            'missing' => $plan->missing($servers, $now),
        ];
    }
}
