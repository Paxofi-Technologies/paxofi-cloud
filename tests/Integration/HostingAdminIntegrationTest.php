<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Catalogue\PublicCatalogue;
use PaxofiCloud\Application\Contracts\DuplicateHostingPlan;
use PaxofiCloud\Application\Contracts\DuplicateHostingServer;
use PaxofiCloud\Application\Hosting\HostingOffers;
use PaxofiCloud\Application\Hosting\HostingPlanDraft;
use PaxofiCloud\Application\Hosting\HostingSales;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Catalogue\PlanState;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Infrastructure\Catalogue\MysqlCatalogueStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingPlanStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingServerStore;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Tests\Support\InMemoryHostingSalesStore;
use PaxofiCloud\Tests\Support\MutableClock;

/** Hosting plans and servers on MySQL (migration 0074; THREAT-MODEL-HOSTING.md HO-1, HO-2). */
final class HostingAdminIntegrationTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
    }

    /** @return array{MysqlHostingPlanStore, MysqlHostingServerStore, MysqlCatalogueStore} */
    private function stores(): array
    {
        $container = AppFactory::create(self::basePath())->container();
        $connection = Resolve::get($container, Connection::class);
        $repository = Resolve::get($container, Repository::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $transactions = Resolve::get($container, TransactionManager::class);
        $catalogue = new MysqlCatalogueStore($repository);

        return [new MysqlHostingPlanStore($connection, $repository, $transactions, $catalogue), new MysqlHostingServerStore($connection, $repository, $transactions), $catalogue];
    }

    public function testAPlanKeepsItsPriceHistoryAndIsPublicOnlyWhileItIsSold(): void
    {
        [$plans, $servers, $catalogue] = $this->stores();
        $at = new \DateTimeImmutable('2026-12-01T10:00:00.000001Z');
        $id = $plans->create('starter', self::draft(['annual' => 2_000_000, 'monthly' => 200_000]), $at);

        $plan = $plans->find($id);
        self::assertNotNull($plan);
        self::assertSame([PlanState::Draft, 'paxofi_starter', 900], [$plan->definition->state, $plan->package, $plan->costs['annual']->minorUnits]);
        self::assertSame([], $plan->definition->options);

        $later = $at->modify('+1 day');
        self::assertSame(1, $plans->change($id, $plan->version, self::draft(['annual' => 2_100_000]), $later), 'only the changed amount gets a row');
        self::assertNull($plans->change($id, $plan->version, self::draft(['annual' => 1]), $later), 'a stale version changes nothing');

        $changed = $plans->find($id);
        self::assertNotNull($changed);
        self::assertSame([BillingCycle::Annual], $changed->definition->cycles, 'monthly is no longer offered');
        self::assertCount(5, $changed->definition->prices, 'old prices stay');

        self::assertFalse($plans->move($id, $plan->version, PlanState::Active, $later));
        self::assertTrue($plans->move($id, $changed->version, PlanState::Active, $later->modify('+1 second')));
        $active = $catalogue->plan('starter');
        self::assertNotNull($active);
        self::assertTrue($active->isForSale($later->modify('+1 minute')));
        // HO-96: on the website only while hosting is sold to everyone and an open server has the package.
        $clock = new MutableClock($later->modify('+1 minute'));
        $website = static fn (string $level): array => (new PublicCatalogue($catalogue, $clock, new HostingOffers($plans, $servers, $clock, new HostingSales(new InMemoryHostingSalesStore($level)))))->view()['products'];
        self::assertSame([], $website('on'), 'no open server');
        $server = str_repeat('7', 32);
        $servers->add(new HostingServer($server, 'Web 7', 'web7.hosting.test', ServerState::Open, 200, 80, diskGb: 140), str_repeat('5', 32), $later);
        $servers->recordReading($server, new ServerReading(0, 10, [$changed->package]), $later);
        self::assertSame([], $website('test'));
        $products = $website('on');
        self::assertCount(1, $products);
        self::assertSame(['hosting'], array_column($products, 'kind'));
        self::assertStringContainsString('"starter"', (string) json_encode($products));
        self::assertStringNotContainsString($changed->package, (string) json_encode($products), 'the package name stays internal');

        $this->expectException(DuplicateHostingPlan::class);
        $plans->create('starter', self::draft(['annual' => 5]), $later);
    }

    public function testAServerKeepsItsLastGoodReading(): void
    {
        [, $servers] = $this->stores();
        $at = new \DateTimeImmutable('2026-12-01T10:00:00Z');
        $id = str_repeat('a', 32);
        $servers->add(new HostingServer($id, 'Web 1', 'web1.hosting.test', ServerState::Draining, 200, 80, diskGb: 120), 'staff', $at);
        self::assertNull($servers->find($id)?->reading);
        self::assertSame(120, $servers->find($id)?->diskGb);

        $servers->recordReading($id, new ServerReading(3, 40, ['b', 'aa']), $at);
        $servers->recordReading($id, new ServerReading(4, 41, ['aa', 'cc']), $at->modify('+10 minutes'));
        $servers->recordFailure($id, 'unreachable', $at->modify('+20 minutes'));
        $servers->change($id, 'Web one', 150, 70, 140, 'staff', $at);
        self::assertTrue($servers->move($id, ServerState::Draining, ServerState::Open, 'staff', $at));
        self::assertFalse($servers->move($id, ServerState::Draining, ServerState::Off, 'staff', $at));

        $server = $servers->find($id);
        self::assertNotNull($server);
        self::assertSame(['Web one', 150, 70, 140, ServerState::Open, 'unreachable'], [$server->name, $server->maxAccounts, $server->maxDiskPercent, $server->diskGb, $server->state, $server->lastCode]);
        self::assertSame([4, 41, ['aa', 'cc']], [$server->reading?->accounts, $server->reading?->diskPercent, $server->reading?->packages]);
        self::assertSame('10:10', $server->readAt?->format('H:i'));

        $this->expectException(DuplicateHostingServer::class);
        $servers->add(new HostingServer(str_repeat('b', 32), 'Web 2', 'web1.hosting.test', ServerState::Draining, 200, 80), 'staff', $at);
    }

    /** @param array<string, int> $first first-term naira price by cycle */
    private static function draft(array $first): HostingPlanDraft
    {
        $cycles = [];
        foreach ($first as $cycle => $minor) {
            $cycles[] = ['cycle' => $cycle, 'ngn_first_minor' => $minor, 'ngn_renewal_minor' => 2_500_000, 'usd_first_minor' => 2000, 'usd_renewal_minor' => 2500, 'cost_minor' => 900, 'cost_currency' => 'USD'];
        }
        $draft = HostingPlanDraft::fromInput(['name' => 'Starter', 'description' => '', 'package' => 'paxofi_starter', 'cycles' => $cycles]);
        self::assertNotNull($draft);

        return $draft;
    }
}
