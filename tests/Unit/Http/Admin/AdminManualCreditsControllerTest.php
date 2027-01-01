<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http\Admin;

use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Payments\ManualCredits\ManualBankCredits;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPrincipal;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\Controllers\Admin\AdminManualCreditsController;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\FixedSwitchReader;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryManualCreditStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Manual bank credit over HTTP (THREAT-MODEL-PAYMENTS.md §22): fixed codes and statuses, nothing else. */
final class AdminManualCreditsControllerTest extends TestCase
{
    private const string FEMI = 'b3000000000000000000000000000003';
    private const string BOLA = 'b1000000000000000000000000000001';
    private const string ACCOUNT = 'a1000000000000000000000000000001';

    private AdminManualCreditsController $controller;

    protected function setUp(): void
    {
        $store = new InMemoryManualCreditStore();
        $store->naira = [self::ACCOUNT];
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::FEMI, 'active', StaffRole::Finance);
        $directory->add(self::BOLA, 'active', StaffRole::Billing);
        $trail = AuditFixtures::trail(new InMemoryAuditLog());
        $this->controller = new AdminManualCreditsController(new ManualBankCredits(
            new StaffAuthorizer($directory, $trail),
            $store,
            new FixedSwitchReader(OperatingSwitch::ManualBankCredit),
            new ScriptedRateLimiter(),
            static fn (string $staffId, string $code, ClientContext $client): bool => $code === '123456',
            new FixedClock(new \DateTimeImmutable('2027-01-01T10:00:00Z')),
            $trail,
            $directory,
            new RecordingOutbox(),
            new RecordingLogger(),
        ));
    }

    private static function as(string $staffId, StaffRole $role): AdminContext
    {
        return new AdminContext(null, new StaffPrincipal($staffId, [$role]));
    }

    /**
     * @param \Closure(Request): HttpResponse $call
     * @param array<string, mixed>|string $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function sent(\Closure $call, array|string $body): array
    {
        $response = $call(new Request('POST', '/admin-api/v1/manual-credits', ['content-type' => 'application/json'], is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR)));
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body(), true, 8, JSON_THROW_ON_ERROR);

        return [$response->status(), $decoded];
    }

    public function testAskApproveAndTheRefusals(): void
    {
        $femi = self::as(self::FEMI, StaffRole::Finance);
        $bola = self::as(self::BOLA, StaffRole::Billing);
        $ask = ['account_id' => self::ACCOUNT, 'amount_minor' => 2_500_000, 'received_on' => '2026-12-30', 'reference' => 'FT26364A1B', 'sender_name' => 'ADA OBI', 'receiving_last4' => '4821', 'note' => 'Paid into GTBank.', 'code' => '123456'];

        self::assertSame(400, self::sent(fn (Request $r): HttpResponse => $this->controller->request($r, $femi), 'not json')[0]);
        [$status, $body] = self::sent(fn (Request $r): HttpResponse => $this->controller->request($r, $femi), $ask);
        self::assertSame(200, $status);
        self::assertSame(['status' => 'pending_approval', 'number' => 'PXM-2027-000001'], ['status' => $body['status'] ?? null, 'number' => $body['number'] ?? null]);
        self::assertSame(409, self::sent(fn (Request $r): HttpResponse => $this->controller->request($r, $femi), $ask)[0], 'the reference is taken');
        self::assertSame(403, self::sent(fn (Request $r): HttpResponse => $this->controller->request($r, $femi), ['code' => '000000', 'reference' => 'FT999999'] + $ask)[0]);
        self::assertSame(422, self::sent(fn (Request $r): HttpResponse => $this->controller->request($r, $femi), ['amount_minor' => 1] + $ask)[0]);

        $id = $body['id'] ?? null;
        self::assertIsString($id);
        $approve = ['id' => $id, 'stage' => 'credit', 'note' => 'Seen on the statement.', 'code' => '123456', 'statement_checked' => true];
        self::assertSame(403, self::sent(fn (Request $r): HttpResponse => $this->controller->approve($r, $femi), $approve)[0], 'Finance cannot approve');
        [$status, $body] = self::sent(fn (Request $r): HttpResponse => $this->controller->approve($r, $bola), $approve);
        self::assertSame([200, 'credited'], [$status, $body['status'] ?? null]);
        self::assertSame(409, self::sent(fn (Request $r): HttpResponse => $this->controller->approve($r, $bola), $approve)[0], 'already decided');
    }
}
