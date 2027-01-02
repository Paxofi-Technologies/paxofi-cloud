<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Catalogue;

use PaxofiCloud\Application\Catalogue\PublicCatalogue;
use PaxofiCloud\Application\Hosting\HostingOffers;
use PaxofiCloud\Application\Hosting\HostingPlan;
use PaxofiCloud\Application\Hosting\HostingPlanDraft;
use PaxofiCloud\Application\Hosting\HostingSales;
use PaxofiCloud\Domain\Catalogue\CatalogueProduct;
use PaxofiCloud\Domain\Catalogue\PlanDefinition;
use PaxofiCloud\Domain\Catalogue\PlanState;
use PaxofiCloud\Domain\Catalogue\ProductKind;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Tests\Support\CatalogueFixtures as F;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryCatalogueStore;
use PaxofiCloud\Tests\Support\InMemoryHostingPlans;
use PaxofiCloud\Tests\Support\InMemoryHostingSalesStore;
use PaxofiCloud\Tests\Support\InMemoryHostingServers;
use PHPUnit\Framework\TestCase;

/** CAT-006, PRC-006; commerce threat model C-07, C-09. */
final class PublicCatalogueTest extends TestCase
{
    public function testOnlyPlansOnSaleAreListedWithBothCurrencies(): void
    {
        $store = new InMemoryCatalogueStore([F::vpsProduct([
            F::vpsPlan(),
            F::vpsPlan(PlanState::Draft, slug: 'vps-draft'),
            F::vpsPlan(PlanState::Deprecated, slug: 'vps-old'),
        ])]);
        $view = (new PublicCatalogue($store, new FixedClock(new \DateTimeImmutable('2026-10-20 12:00:00 UTC')), self::hosting()))->view();

        self::assertSame(['NGN', 'USD'], $view['currencies']);
        self::assertCount(1, $view['products']);
        $plans = self::dig($view, 'products', 0, 'plans');
        self::assertSame(['vps-small'], array_column(self::list($plans), 'slug'));
        self::assertSame(['cycle' => 'annual', 'months' => 12, 'prices' => [
            'NGN' => ['first_term' => 15_000_000, 'renewal' => 16_500_000],
            'USD' => ['first_term' => 10_000, 'renewal' => 11_000],
        ]], self::dig($plans, 0, 'cycles', 1));
        self::assertSame(['monthly' => ['NGN' => 50_000, 'USD' => 300], 'annual' => ['NGN' => 500_000, 'USD' => 3_000]], self::dig($plans, 0, 'options', 1, 'unit_prices'));
        self::assertSame(['fsn1', 'hel1'], array_column(self::list(self::dig($plans, 0, 'options', 0, 'choices')), 'code'));
    }

    public function testProductsWithNothingOnSaleAreLeftOut(): void
    {
        $store = new InMemoryCatalogueStore([F::vpsProduct([F::vpsPlan(PlanState::Draft)])]);

        self::assertSame([], (new PublicCatalogue($store, new FixedClock(new \DateTimeImmutable('2026-10-20 UTC')), self::hosting()))->view()['products']);
    }

    /** CustomerPayloadHasNoProviderDataTest (C-09): only allow-listed keys at every level. */
    public function testThePayloadUsesOnlyAllowListedKeys(): void
    {
        $view = (new PublicCatalogue(new InMemoryCatalogueStore([F::vpsProduct([F::vpsPlan()])]), new FixedClock(new \DateTimeImmutable('2026-10-20 UTC')), self::hosting()))->view();
        $allowed = ['currencies', 'products', 'slug', 'kind', 'name', 'description', 'plans', 'cycles', 'cycle', 'months', 'prices', 'first_term', 'renewal',
            'NGN', 'USD', 'options', 'code', 'label', 'type', 'required', 'min', 'max', 'choices', 'unit_prices', 'monthly', 'annual'];
        $walk = function (mixed $node) use (&$walk, $allowed): void {
            if (!is_array($node)) {
                return;
            }
            foreach ($node as $key => $child) {
                if (is_string($key)) {
                    self::assertContains($key, $allowed, 'unexpected key in the public catalogue');
                }
                $walk($child);
            }
        };
        $walk($view);
        self::assertStringNotContainsStringIgnoringCase('plan-vps-small', (string) json_encode($view), 'internal IDs stay internal');
    }

    /** HO-96, H-42: hosting follows the "Hosting sales" switch and is listed only when it can be ordered. */
    public function testHostingIsListedOnlyWhileItIsSoldToEveryoneAndCanBeOrdered(): void
    {
        $plans = self::hostingPlans();
        $listed = static function (?string $level, ServerState $server = ServerState::Open, bool $fail = false, string $show = 'slug') use ($plans): array {
            $sales = new InMemoryHostingSalesStore($level);
            $sales->fail = $fail;
            $product = new CatalogueProduct('prod-hosting', 'hosting', ProductKind::Hosting, 'Web hosting', '', array_map(static fn (HostingPlan $p): PlanDefinition => $p->definition, $plans->all()));
            $view = (new PublicCatalogue(new InMemoryCatalogueStore([$product]), new FixedClock(self::hostingTime()), self::hosting($sales, $plans, $server)))->view();

            return $view['products'] === [] ? [] : array_column(self::list(self::dig($view, 'products', 0, 'plans')), $show);
        };

        self::assertSame(['starter'], $listed('on'), 'the draft plan stays hidden');
        self::assertSame(['popular'], $listed('on', show: 'label'), 'HO-98');
        self::assertSame([], $listed('test'), 'test customers only is not public');
        self::assertSame([], $listed('off'));
        self::assertSame([], $listed(null));
        self::assertSame([], $listed('on', fail: true), 'a switch that cannot be read is Off');
        self::assertSame([], $listed('on', ServerState::Draining), 'no open server, nothing to order');
    }

    private static function hostingTime(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-10-20 12:00:00 UTC');
    }

    private static function hostingPlans(): InMemoryHostingPlans
    {
        $plans = new InMemoryHostingPlans();
        $before = self::hostingTime()->modify('-1 day');
        foreach (['starter', 'draft'] as $slug) {
            $draft = HostingPlanDraft::fromInput(['name' => ucfirst($slug), 'description' => 'One website', 'label' => 'popular', 'package' => 'paxofi_starter', 'cycles' => [
                ['cycle' => 'annual', 'ngn_first_minor' => 2_000_000, 'ngn_renewal_minor' => 2_500_000, 'usd_first_minor' => 2000, 'usd_renewal_minor' => 2500, 'cost_minor' => 900, 'cost_currency' => 'USD'],
            ]]);
            self::assertNotNull($draft);
            $id = $plans->create($slug, $draft, $before);
            if ($slug === 'starter') {
                $plans->move($id, $plans->plans[$id]->version, PlanState::Active, $before);
            }
        }

        return $plans;
    }

    private static function hosting(?InMemoryHostingSalesStore $sales = null, ?InMemoryHostingPlans $plans = null, ServerState $state = ServerState::Open): HostingOffers
    {
        $servers = new InMemoryHostingServers();
        $id = str_repeat('5', 32);
        $servers->add(new HostingServer($id, 'Web 1', 'web1.hosting.test', $state, 200, 80), 'staff', self::hostingTime());
        $servers->recordReading($id, new ServerReading(0, 10, ['paxofi_starter']), self::hostingTime());

        return new HostingOffers($plans ?? new InMemoryHostingPlans(), $servers, new FixedClock(self::hostingTime()), new HostingSales($sales ?? new InMemoryHostingSalesStore('off')));
    }

    private static function dig(mixed $node, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($node);
            self::assertArrayHasKey($key, $node);
            $node = $node[$key];
        }

        return $node;
    }

    /** @return array<array-key, mixed> */
    private static function list(mixed $node): array
    {
        self::assertIsArray($node);

        return $node;
    }
}
