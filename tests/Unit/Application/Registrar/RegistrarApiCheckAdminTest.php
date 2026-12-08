<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Registrar;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\ProviderCredentialStatus;
use PaxofiCloud\Application\Registrar\ApiCheckRun;
use PaxofiCloud\Application\Registrar\ApiProbeResult;
use PaxofiCloud\Application\Registrar\RegistrarApiCheckAdmin;
use PaxofiCloud\Application\Registrar\SyncRequestRefused;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryApiCheckStore;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryProviderSyncRequests;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/** The go54 API check panel (THREAT-MODEL-DOMAIN-PRICING.md GO-10). */
final class RegistrarApiCheckAdminTest extends TestCase
{
    private const string CATALOGUE = 'c0000000000000000000000000000000';
    private const string FINANCE = 'f0000000000000000000000000000000';
    private const string SUPPORT = 'e0000000000000000000000000000000';

    private InMemoryApiCheckStore $store;
    private InMemoryProviderSyncRequests $requests;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    /** @var array<string, array{updated_at: \DateTimeImmutable, review_due_on: \DateTimeImmutable}> */
    private array $configured = [];
    private RegistrarApiCheckAdmin $admin;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $directory->add(self::FINANCE, 'active', StaffRole::Finance);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $this->store = new InMemoryApiCheckStore();
        $this->requests = new InMemoryProviderSyncRequests();
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-08T09:00:00Z'));
        $status = new class ($this) implements ProviderCredentialStatus {
            public function __construct(private RegistrarApiCheckAdminTest $test)
            {
            }

            public function configured(): array
            {
                return $this->test->configured();
            }
        };
        $trail = AuditFixtures::trail($this->audit);
        $this->admin = new RegistrarApiCheckAdmin('go54', 'go54-staging', new StaffAuthorizer($directory, $trail), $this->store, $this->requests, $status, $this->clock, $trail);
    }

    /** @return array<string, array{updated_at: \DateTimeImmutable, review_due_on: \DateTimeImmutable}> */
    public function configured(): array
    {
        return $this->configured;
    }

    private function connect(): void
    {
        $this->configured['go54-staging'] = ['updated_at' => new \DateTimeImmutable('2026-12-08T08:00:00Z'), 'review_due_on' => new \DateTimeImmutable('2027-12-08')];
    }

    public function testCatalogueSeesTheNewestCheckOfThisRegistrarOnly(): void
    {
        $this->connect();
        $this->store->save(new ApiCheckRun(str_repeat('a', 32), 'go54', 'manual', new \DateTimeImmutable('2026-12-08T08:30:00Z'), null, [
            new ApiProbeResult('version', 200, 'ok', 'json', 18, '{version:string}'),
            new ApiProbeResult('credits', 401, 'unauthorised', 'html', 900, null),
        ]));
        $this->store->save(new ApiCheckRun(str_repeat('b', 32), 'other', 'manual', new \DateTimeImmutable('2026-12-08T08:40:00Z'), 'unauthorised', []));

        $view = $this->admin->overview(self::CATALOGUE, AuditFixtures::client());

        self::assertTrue($view['connected']);
        self::assertTrue($view['can_run']);
        self::assertNull($view['pending_since']);
        self::assertNull($view['next_request_at']);
        self::assertSame([
            'checked_at' => '2026-12-08T08:30:00+00:00',
            'trigger' => 'manual',
            'outcome' => 'done',
            'reason' => null,
            'calls' => [
                ['operation' => 'version', 'status' => 200, 'outcome' => 'ok', 'content' => 'json', 'bytes' => 18, 'shape' => '{version:string}'],
                ['operation' => 'credits', 'status' => 401, 'outcome' => 'unauthorised', 'content' => 'html', 'bytes' => 900, 'shape' => null],
            ],
        ], $view['latest']);
        self::assertSame([], $this->audit->types(), 'reading is not audited');
    }

    public function testFinanceMayReadButNotRunAndSupportMayDoNeither(): void
    {
        $this->connect();
        self::assertFalse($this->admin->overview(self::FINANCE, AuditFixtures::client())['can_run']);
        foreach ([fn () => $this->admin->requestCheck(self::FINANCE, AuditFixtures::client()), fn () => $this->admin->overview(self::SUPPORT, AuditFixtures::client())] as $call) {
            try {
                $call();
                self::fail('expected StaffPermissionDenied');
            } catch (StaffPermissionDenied) {
            }
        }
        self::assertSame([], $this->requests->requests);
    }

    public function testARunIsQueuedOnItsOwnQueueAuditedAndLimitedToOnceInTenMinutes(): void
    {
        $this->connect();
        $this->admin->requestCheck(self::CATALOGUE, AuditFixtures::client());

        self::assertSame('go54_api', $this->requests->requests[0]['provider']);
        self::assertSame(['actor' => self::CATALOGUE, 'provider' => 'go54', 'kind' => 'api_check'], $this->audit->events[0]->details);
        $view = $this->admin->overview(self::CATALOGUE, AuditFixtures::client());
        self::assertSame('2026-12-08T09:00:00+00:00', $view['pending_since']);
        self::assertSame('2026-12-08T09:10:00+00:00', $view['next_request_at']);

        $this->clock->advance('+4 minutes');
        try {
            $this->admin->requestCheck(self::CATALOGUE, AuditFixtures::client());
            self::fail('expected SyncRequestRefused');
        } catch (SyncRequestRefused $e) {
            self::assertSame(SyncRequestRefused::TOO_SOON, $e->reason);
            self::assertSame(360, $e->retryAfter);
        }
        self::assertCount(1, $this->requests->requests);
        self::assertSame([AuditEventType::PROVIDER_PRICES_SYNC_REQUESTED, AuditEventType::PROVIDER_PRICES_SYNC_REQUEST_REFUSED], $this->audit->types());

        $this->clock->advance('+6 minutes');
        $this->admin->requestCheck(self::CATALOGUE, AuditFixtures::client());
        self::assertCount(2, $this->requests->requests);
    }

    public function testAPriceSyncRequestDoesNotBlockTheApiCheck(): void
    {
        $this->connect();
        $this->requests->add('go54', self::CATALOGUE, $this->clock->now());

        $this->admin->requestCheck(self::CATALOGUE, AuditFixtures::client());

        self::assertCount(2, $this->requests->requests);
    }

    public function testNoRunUntilGo54IsConnected(): void
    {
        self::assertFalse($this->admin->overview(self::CATALOGUE, AuditFixtures::client())['connected']);
        try {
            $this->admin->requestCheck(self::CATALOGUE, AuditFixtures::client());
            self::fail('expected SyncRequestRefused');
        } catch (SyncRequestRefused $e) {
            self::assertSame(SyncRequestRefused::NOT_CONNECTED, $e->reason);
        }
        self::assertSame([], $this->requests->requests);
        self::assertSame([AuditEventType::PROVIDER_PRICES_SYNC_REQUEST_REFUSED], $this->audit->types());
    }
}
