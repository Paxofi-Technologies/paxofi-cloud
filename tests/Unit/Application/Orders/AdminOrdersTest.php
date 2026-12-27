<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Orders;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\AdminOrderSearch;
use PaxofiCloud\Application\Orders\AdminOrderQuery;
use PaxofiCloud\Application\Orders\AdminOrders;
use PaxofiCloud\Application\Orders\AdminOrdersThrottled;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** The admin Orders screen (payments PY-21, PT-32, PT-33, PT-35, PT-37). */
final class AdminOrdersTest extends TestCase
{
    private const string SUPPORT = 'e0000000000000000000000000000000';
    private const string CATALOGUE = 'c0000000000000000000000000000000';
    private const string ORDER = 'd3000000000000000000000000000001';
    private const string ACCOUNT = 'd1000000000000000000000000000001';

    private InMemoryAuditLog $log;
    private ScriptedRateLimiter $limiter;
    private FakeOrderSearch $search;
    private AdminOrders $orders;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $this->log = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
        $this->search = new FakeOrderSearch();
        $trail = AuditFixtures::trail($this->log);
        $this->orders = new AdminOrders(new StaffAuthorizer($directory, $trail), $this->search, $this->limiter, $trail);
    }

    public function testAPageIsTheNewestFiftyWithACursorForTheRest(): void
    {
        $this->search->rows = 51;

        $page = $this->orders->page(self::SUPPORT, [], AuditFixtures::client());

        self::assertCount(50, $page['orders']);
        self::assertSame('cursor-49', $page['next_before']);
        self::assertArrayNotHasKey('cursor', $page['orders'][0]);
        self::assertContains('pending_payment', $page['statuses']);
        self::assertSame(AdminOrderQuery::PAGE_SIZE + 1, $this->search->limit);
    }

    public function testTheLastPageHasNoCursor(): void
    {
        $this->search->rows = 3;

        self::assertNull($this->orders->page(self::SUPPORT, [], AuditFixtures::client())['next_before']);
    }

    public function testASearchIsAuditedOncePerMinuteWithTheKindButNotTheTerm(): void
    {
        $this->search->rows = 1;
        $this->orders->page(self::SUPPORT, ['q' => 'alice@example.test', 'status' => 'paid'], AuditFixtures::client());
        $this->orders->page(self::SUPPORT, ['q' => 'alice@example.test', 'status' => 'paid'], AuditFixtures::client());
        $this->orders->page(self::SUPPORT, ['q' => 'bob@example.test', 'status' => 'paid'], AuditFixtures::client());

        $searched = array_values(array_filter($this->log->events, static fn ($e): bool => $e->type === AuditEventType::ORDER_SEARCHED));
        self::assertCount(2, $searched, 'a repeat of one search within the minute is one look; another term is another');
        self::assertSame(['subject' => self::SUPPORT, 'rows' => 1, 'filter_status' => 'paid', 'filter_search' => 'email'], $searched[0]->details);
        self::assertStringNotContainsString('alice', json_encode($this->log->events, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(hash('sha256', 'alice@example.test'), json_encode($this->log->events, JSON_THROW_ON_ERROR));
    }

    public function testAViewIsAuditedWithTheOrderAndAccount(): void
    {
        $detail = $this->orders->detail(self::SUPPORT, strtoupper(self::ORDER), AuditFixtures::client());
        $this->orders->detail(self::SUPPORT, self::ORDER, AuditFixtures::client());

        self::assertNotNull($detail);
        self::assertSame(self::ORDER, $this->search->detailId);
        $viewed = array_values(array_filter($this->log->events, static fn ($e): bool => $e->type === AuditEventType::ORDER_VIEWED));
        self::assertCount(1, $viewed, 'a repeat view within five minutes is one look');
        self::assertSame(['subject' => self::SUPPORT, 'order' => self::ORDER], $viewed[0]->details);
        self::assertSame(self::ACCOUNT, $viewed[0]->accountId);
    }

    public function testAnUnknownOrderIsNullAndNotAudited(): void
    {
        self::assertNull($this->orders->detail(self::SUPPORT, str_repeat('0', 32), AuditFixtures::client()));
        self::assertSame([], array_filter($this->log->events, static fn ($e): bool => $e->type === AuditEventType::ORDER_VIEWED));
    }

    public function testAMalformedIdIsRefusedBeforeTheQuery(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->orders->detail(self::SUPPORT, "1' OR '1'='1", AuditFixtures::client());
        } finally {
            self::assertNull($this->search->detailId);
        }
    }

    public function testStaffWithoutCustomerViewAreRefused(): void
    {
        foreach ([fn () => $this->orders->page(self::CATALOGUE, [], AuditFixtures::client()), fn () => $this->orders->detail(self::CATALOGUE, self::ORDER, AuditFixtures::client())] as $call) {
            try {
                $call();
                self::fail('Catalogue does not hold customer.view');
            } catch (StaffPermissionDenied) {
            }
        }
        self::assertNull($this->search->limit);
        self::assertNull($this->search->detailId);
    }

    public function testRequestsAreLimitedPerStaffMember(): void
    {
        $this->limiter->hits['admin-orders:' . self::SUPPORT] = AdminOrders::REQUESTS_PER_MINUTE;

        try {
            $this->orders->page(self::SUPPORT, [], AuditFixtures::client());
            self::fail('not throttled');
        } catch (AdminOrdersThrottled $e) {
            self::assertSame(60, $e->retryAfter);
        }
        self::assertNull($this->search->limit);
    }

    public function testTheDetailListsTheOrdersDomainsWithTheirPrivacy(): void
    {
        $domains = new \PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore();
        $domains->domain('f1000000000000000000000000000001', self::ACCOUNT, 'example.com', order: self::ORDER);
        $domains->domain('f2000000000000000000000000000002', self::ACCOUNT, 'other.com', order: str_repeat('9', 32));
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $trail = AuditFixtures::trail($this->log);
        $orders = new AdminOrders(new StaffAuthorizer($directory, $trail), $this->search, $this->limiter, $trail, $domains);

        $detail = $orders->detail(self::SUPPORT, self::ORDER, AuditFixtures::client());

        self::assertIsArray($detail);
        $listed = $detail['domains'] ?? null;
        self::assertIsArray($listed);
        self::assertCount(1, $listed, 'PV-123: this order only');
        $first = $listed[0] ?? null;
        self::assertIsArray($first);
        self::assertSame(['example.com', 'private', true, 'spaceship', false], [$first['name'], $first['privacy'], $first['changeable'], $first['registrar'], $first['simulated']]);
    }
}

final class FakeOrderSearch implements AdminOrderSearch
{
    public int $rows = 0;
    public ?int $limit = null;
    public ?string $detailId = null;

    public function search(AdminOrderQuery $query, int $limit): array
    {
        $this->limit = $limit;
        $out = [];
        for ($i = 0; $i < min($this->rows, $limit); $i++) {
            $out[] = [
                'id' => sprintf('%032x', $i), 'number' => sprintf('PXO-2026-%06d', $i + 1), 'status' => 'paid', 'currency' => 'NGN',
                'total_minor' => 100, 'placed_at' => '2026-10-31T10:00:00+00:00', 'flagged_for_review' => false, 'account_id' => str_repeat('a', 32),
                'invoice_number' => null, 'invoice_status' => null, 'attempts' => 0, 'last_attempt_state' => null, 'outside_refund' => false, 'needs_staff' => false, 'refund_failed' => false, 'refund_undecided' => false,
                'owner_name' => null, 'owner_email' => null, 'cursor' => 'cursor-' . $i,
            ];
        }

        return $out;
    }

    public function detail(string $orderId): ?array
    {
        $this->detailId = $orderId;
        if ($orderId === str_repeat('0', 32)) {
            return null;
        }

        return ['order' => ['id' => $orderId], 'lines' => [], 'invoice' => null, 'attempts' => [], 'customer' => ['account_id' => 'd1000000000000000000000000000001', 'owner_name' => 'Alice', 'owner_email' => 'alice@example.test']];
    }
}
