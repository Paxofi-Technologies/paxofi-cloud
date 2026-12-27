<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Payments\CreditHoldRefused;
use PaxofiCloud\Application\Payments\StaffCustomerCredit;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryCustomerCreditStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** A customer's credit for staff (THREAT-MODEL-PAYMENTS.md TF-11, PT-93); the money rules are tested on MySQL. */
final class StaffCustomerCreditTest extends TestCase
{
    private const string BOLA = 'b1000000000000000000000000000001';
    private const string CHIKA = 'b1000000000000000000000000000002';
    private const string SUPPORT = 'b2000000000000000000000000000002';
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string CODE = '123456';

    private InMemoryCustomerCreditStore $store;
    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    private RecordingOutbox $outbox;
    /** @var list<string> */
    private array $codes = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryCustomerCreditStore(self::ACCOUNT, 'ada@example.test');
        $this->audit = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
        $this->outbox = new RecordingOutbox();
    }

    private function desk(): StaffCustomerCredit
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::BOLA, 'active', StaffRole::Billing);
        $directory->add(self::CHIKA, 'active', StaffRole::Billing);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $directory->profiles = [
            self::BOLA => ['email' => 'bola@example.test', 'full_name' => 'Bola'],
            self::CHIKA => ['email' => 'chika@example.test', 'full_name' => 'Chika'],
        ];
        $trail = AuditFixtures::trail($this->audit);

        return new StaffCustomerCredit(
            new StaffAuthorizer($directory, $trail),
            $this->store,
            $this->limiter,
            function (string $staffId, string $code, ClientContext $client): bool {
                $this->codes[] = $code;

                return $code === self::CODE;
            },
            new FixedClock(new \DateTimeImmutable('2026-12-26T18:00:00Z')),
            $trail,
            $directory,
            $this->outbox,
            new RecordingLogger(),
        );
    }

    /** @return array<string, mixed> */
    private static function input(string $note = 'The bank took it back.', string $code = self::CODE): array
    {
        return ['account_id' => self::ACCOUNT, 'note' => $note, 'code' => $code];
    }

    private function refusal(\Closure $action): string
    {
        try {
            $action();
        } catch (CreditHoldRefused $e) {
            return $e->reason;
        }
        self::fail('Expected a refusal.');
    }

    public function testAHoldIsPlacedAndLiftedByTwoPeopleOnRecord(): void
    {
        $this->desk()->hold(self::BOLA, AuditFixtures::client(), self::input('  The bank took it back. '));
        self::assertSame('The bank took it back.', $this->store->hold['note'] ?? null);
        self::assertSame(CreditHoldRefused::OWN_HOLD, $this->refusal(fn () => $this->desk()->lift(self::BOLA, AuditFixtures::client(), self::input())));
        $this->desk()->lift(self::CHIKA, AuditFixtures::client(), self::input('Settled.'));

        self::assertNull($this->store->hold);
        self::assertSame([AuditEventType::CREDIT_HELD, AuditEventType::CREDIT_HOLD_REFUSED, AuditEventType::CREDIT_HOLD_LIFTED], $this->audit->types());
        self::assertSame([self::ACCOUNT, self::BOLA], [$this->audit->events[0]->accountId, $this->audit->events[0]->details['actor'] ?? null]);
        self::assertStringNotContainsString('bank', json_encode($this->audit->events[0]->details, JSON_THROW_ON_ERROR), 'the note stays with the hold');
        self::assertSame([EmailTemplates::BILLING_CREDIT_HOLD], array_values(array_unique(array_column($this->outbox->queued, 'template'))));
        self::assertSame(['held', 'held', 'lifted', 'lifted'], array_map(static fn (array $q): string => $q['parameters']['event'] ?? '', $this->outbox->queued));
        self::assertArrayNotHasKey('note', $this->outbox->queued[0]['parameters']);
    }

    public function testAHoldNeedsTheRightANoteAndACode(): void
    {
        $denied = 0;
        foreach (['search', 'hold', 'lift'] as $action) {
            try {
                $this->desk()->{$action}(self::SUPPORT, AuditFixtures::client(), self::input());
            } catch (StaffPermissionDenied) {
                ++$denied;
            }
        }
        self::assertSame(3, $denied);
        foreach ([self::input(''), self::input('  '), self::input(str_repeat('x', 501)), self::input("a\x07b"), self::input() + ['extra' => 1], ['account_id' => 'nope'] + self::input()] as $bad) {
            $this->limiter = new ScriptedRateLimiter();
            self::assertSame(CreditHoldRefused::INVALID, $this->refusal(fn () => $this->desk()->hold(self::BOLA, AuditFixtures::client(), $bad)));
        }
        self::assertSame([], $this->codes, 'a malformed request never spends a code');
        self::assertSame(CreditHoldRefused::STEP_UP, $this->refusal(fn () => $this->desk()->hold(self::BOLA, AuditFixtures::client(), self::input(code: '000000'))));
        self::assertNull($this->store->hold);
        self::assertSame([], $this->outbox->queued);
    }

    public function testCodesAreLimited(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->refusal(fn () => $this->desk()->hold(self::BOLA, AuditFixtures::client(), self::input(code: '000000')));
        }

        self::assertSame(CreditHoldRefused::THROTTLED, $this->refusal(fn () => $this->desk()->hold(self::BOLA, AuditFixtures::client(), self::input())));
    }

    public function testASearchIsOnRecordWithoutTheTextAndSaysWhoseHoldItIs(): void
    {
        $this->desk()->hold(self::BOLA, AuditFixtures::client(), self::input());
        $found = $this->desk()->search(self::BOLA, AuditFixtures::client(), ['search' => ' ada@example.test ']);

        self::assertEquals([['held_at' => '2026-12-26T18:00:00+00:00', 'held_by_name' => 'Bola', 'note' => 'The bank took it back.', 'mine' => true]], array_column($found, 'hold'));
        self::assertEquals([false], array_map(static fn (array $c): mixed => is_array($c['hold']) ? $c['hold']['mine'] : null, $this->desk()->search(self::CHIKA, AuditFixtures::client(), ['search' => 'ada@example.test'])));
        self::assertSame([], $this->desk()->search(self::BOLA, AuditFixtures::client(), ['search' => 'nobody@example.test']));
        self::assertStringNotContainsString('example.test', json_encode(array_map(static fn ($e): array => $e->details, $this->audit->events), JSON_THROW_ON_ERROR));
        self::assertSame(CreditHoldRefused::INVALID, $this->refusal(fn () => $this->desk()->search(self::BOLA, AuditFixtures::client(), ['search' => 'a'])));
        self::assertSame(CreditHoldRefused::INVALID, $this->refusal(fn () => $this->desk()->search(self::BOLA, AuditFixtures::client(), ['search' => 'abc', 'all' => true])));
    }
}
