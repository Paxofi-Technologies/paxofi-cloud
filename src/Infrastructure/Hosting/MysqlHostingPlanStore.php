<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\CatalogueStore;
use PaxofiCloud\Application\Contracts\DuplicateHostingPlan;
use PaxofiCloud\Application\Contracts\HostingPlanStore;
use PaxofiCloud\Application\Hosting\HostingPlan;
use PaxofiCloud\Application\Hosting\HostingPlanDraft;
use PaxofiCloud\Domain\Catalogue\DatedPrice;
use PaxofiCloud\Domain\Catalogue\PlanState;
use PaxofiCloud\Domain\Catalogue\ProductKind;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Hosting plans in the catalogue tables (THREAT-MODEL-HOSTING.md HO-1). The
 * customer-facing parts come from the catalogue store; the package and cost,
 * which that store must never read (CD-5), are joined here for staff only.
 */
final readonly class MysqlHostingPlanStore implements HostingPlanStore
{
    private const string ADAPTER = 'whm';
    private const string PRODUCT = 'web-hosting';

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
        private CatalogueStore $catalogue,
    ) {
    }

    public function all(): array
    {
        $details = [];
        foreach ($this->repository->fetchAll(
            'SELECT p.id, p.updated_at, m.reference FROM catalogue_plans p
             JOIN catalogue_provider_mappings m ON m.plan_id = p.id WHERE m.adapter = :adapter',
            ['adapter' => self::ADAPTER],
        ) as $row) {
            $details[Row::string($row, 'id')] = [Row::string($row, 'reference'), Row::string($row, 'updated_at')];
        }
        $costs = $this->costs();
        $plans = [];
        foreach ($this->catalogue->products() as $product) {
            foreach ($product->kind === ProductKind::Hosting ? $product->plans : [] as $plan) {
                if (isset($details[$plan->id])) {
                    [$package, $version] = $details[$plan->id];
                    $plans[] = new HostingPlan($plan, $package, $costs[$plan->id] ?? [], $version);
                }
            }
        }

        return $plans;
    }

    public function find(string $id): ?HostingPlan
    {
        foreach ($this->all() as $plan) {
            if ($plan->definition->id === $id) {
                return $plan;
            }
        }

        return null;
    }

    public function create(string $slug, HostingPlanDraft $draft, \DateTimeImmutable $at): string
    {
        $id = bin2hex(random_bytes(16));
        $this->transactions->transaction(function () use ($id, $slug, $draft, $at): void {
            $time = self::utc($at);
            try {
                $added = $this->connection->execute(
                    'INSERT INTO catalogue_plans (id, product_id, slug, name, description, state, created_at, updated_at)
                     SELECT :id, pr.id, :slug, :name, :description, \'draft\', :created, :updated FROM catalogue_products pr WHERE pr.slug = :product',
                    ['id' => $id, 'slug' => $slug, 'name' => $draft->name, 'description' => $draft->description, 'created' => $time, 'updated' => $time, 'product' => self::PRODUCT],
                );
            } catch (\RuntimeException $e) {
                for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                    if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062) {
                        throw new DuplicateHostingPlan('A plan already has that web address.', 0, $e);
                    }
                }
                throw $e;
            }
            if ($added !== 1) {
                throw new \RuntimeException('The web hosting product is missing; run the migrations.');
            }
            $this->write($id, $draft, null, $at);
        });

        return $id;
    }

    public function change(string $id, string $version, HostingPlanDraft $draft, \DateTimeImmutable $at): ?int
    {
        return $this->transactions->transaction(function () use ($id, $version, $draft, $at): ?int {
            $changed = $this->connection->execute(
                'UPDATE catalogue_plans SET name = :name, description = :description, updated_at = :at WHERE id = :id AND updated_at = :version',
                ['id' => $id, 'name' => $draft->name, 'description' => $draft->description, 'at' => self::utc($at), 'version' => $version],
            );

            return $changed === 1 ? $this->write($id, $draft, $this->find($id), $at) : null;
        });
    }

    public function move(string $id, string $version, PlanState $to, \DateTimeImmutable $at): bool
    {
        return $this->connection->execute(
            'UPDATE catalogue_plans SET state = :state, updated_at = :at WHERE id = :id AND updated_at = :version',
            ['id' => $id, 'state' => $to->value, 'at' => self::utc($at), 'version' => $version],
        ) === 1;
    }

    /** Writes the package, cycles and changed amounts; returns the number of new price and cost rows. */
    private function write(string $id, HostingPlanDraft $draft, ?HostingPlan $before, \DateTimeImmutable $at): int
    {
        $time = self::utc($at);
        $this->connection->execute(
            'INSERT INTO catalogue_provider_mappings (plan_id, adapter, reference, updated_at) VALUES (:id, :adapter, :reference, :at)
             ON DUPLICATE KEY UPDATE reference = VALUES(reference), updated_at = VALUES(updated_at)',
            ['id' => $id, 'adapter' => self::ADAPTER, 'reference' => $draft->package, 'at' => $time],
        );
        $this->connection->execute('UPDATE catalogue_plan_cycles SET offered = 0 WHERE plan_id = :id', ['id' => $id]);
        $rows = 0;
        foreach ($draft->cycles as $cycle) {
            $this->connection->execute(
                'INSERT INTO catalogue_plan_cycles (plan_id, cycle, offered) VALUES (:id, :cycle, 1) ON DUPLICATE KEY UPDATE offered = 1',
                ['id' => $id, 'cycle' => $cycle['cycle']->value],
            );
            foreach ($cycle['prices'] as $price) {
                $current = $before === null ? null : DatedPrice::current($before->definition->prices, $cycle['cycle'], $price['first']->currency, $at);
                if ($current !== null && $current->firstTerm->minorUnits === $price['first']->minorUnits && $current->renewal->minorUnits === $price['renewal']->minorUnits) {
                    continue;
                }
                $rows += $this->connection->execute(
                    'INSERT INTO catalogue_prices (id, plan_id, cycle, currency, first_term_minor, renewal_minor, effective_from, created_at)
                     VALUES (:id, :plan, :cycle, :currency, :first, :renewal, :from, :created)',
                    [
                        'id' => bin2hex(random_bytes(16)), 'plan' => $id, 'cycle' => $cycle['cycle']->value, 'currency' => $price['first']->currency->value,
                        'first' => $price['first']->minorUnits, 'renewal' => $price['renewal']->minorUnits, 'from' => $time, 'created' => $time,
                    ],
                );
            }
            $cost = $before?->costs[$cycle['cycle']->value] ?? null;
            if ($cost !== null && $cost->currency === $cycle['cost']->currency && $cost->minorUnits === $cycle['cost']->minorUnits) {
                continue;
            }
            $rows += $this->connection->execute(
                'INSERT INTO catalogue_costs (id, plan_id, cycle, currency, cost_minor, effective_from, created_at)
                 VALUES (:id, :plan, :cycle, :currency, :cost, :from, :created)',
                [
                    'id' => bin2hex(random_bytes(16)), 'plan' => $id, 'cycle' => $cycle['cycle']->value, 'currency' => $cycle['cost']->currency->value,
                    'cost' => $cycle['cost']->minorUnits, 'from' => $time, 'created' => $time,
                ],
            );
        }

        return $rows;
    }

    /** @return array<string, array<string, Money>> the newest cost by plan and cycle, in whichever currency it was last entered */
    private function costs(): array
    {
        $costs = [];
        foreach ($this->repository->fetchAll('SELECT plan_id, cycle, currency, cost_minor FROM catalogue_costs WHERE effective_from <= UTC_TIMESTAMP(6) ORDER BY effective_from') as $row) {
            $costs[Row::string($row, 'plan_id')][Row::string($row, 'cycle')] = Money::of(Row::int($row, 'cost_minor'), Row::string($row, 'currency'));
        }

        return $costs;
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
