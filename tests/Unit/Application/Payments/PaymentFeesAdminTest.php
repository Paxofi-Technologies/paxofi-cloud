<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Payments\PaymentFeeChangeRefused;
use PaxofiCloud\Application\Payments\PaymentFeesAdmin;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryPaymentFeeSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The Payment fees page (THREAT-MODEL-PAYMENTS.md PY-20, PT-28). */
final class PaymentFeesAdminTest extends TestCase
{
    private const string CATALOGUE = 'c0000000000000000000000000000000';
    private const string FINANCE = 'f0000000000000000000000000000000';
    private const string SUPPORT = 'e0000000000000000000000000000000';
    private const string CODE = '123456';

    private InMemoryPaymentFeeSettingsStore $settings;
    private InMemoryAuditLog $audit;
    private PaymentFeesAdmin $admin;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $directory->add(self::FINANCE, 'active', StaffRole::Finance);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $this->settings = new InMemoryPaymentFeeSettingsStore();
        $this->audit = new InMemoryAuditLog();
        $trail = AuditFixtures::trail($this->audit);
        $this->admin = new PaymentFeesAdmin(
            new StaffAuthorizer($directory, $trail),
            $this->settings,
            new ScriptedRateLimiter(),
            static fn (string $staffId, string $code): bool => $code === self::CODE,
            new MutableClock(new \DateTimeImmutable('2026-12-08T12:00:00Z')),
            $trail,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function input(array $overrides = []): array
    {
        return $overrides + [
            'gateway' => 'paystack',
            'currency' => 'NGN',
            'enabled' => true,
            'percent_bp' => 150,
            'flat_minor' => 10_000,
            'flat_waived_below_minor' => 250_000,
            'cap_minor' => 200_000,
            'code' => self::CODE,
        ];
    }

    public function testEveryGatewayStartsOffWithExamples(): void
    {
        $view = $this->admin->overview(self::CATALOGUE, AuditFixtures::client());

        self::assertTrue($view['can_manage']);
        self::assertSame(500, $view['limits']['max_percent_bp']);
        self::assertSame(array_map(static fn (Gateway $g): string => $g->value, Gateway::cases()), array_column($view['settings'], 'gateway'));
        foreach ($view['settings'] as $row) {
            self::assertSame('NGN', $row['currency']);
            self::assertFalse($row['enabled']);
            self::assertNull($row['updated_at']);
            self::assertSame([0, 0, 0], array_column($row['examples'], 'fee'));
        }
    }

    public function testAChangeIsSavedShownAndAuditedWithTheOldValues(): void
    {
        $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input());

        $rule = $this->settings->rule(Gateway::Paystack, Currency::NGN);
        self::assertTrue($rule->enabled);
        self::assertSame([150, 10_000, 250_000, 200_000], [$rule->percentBp, $rule->flatMinor, $rule->flatWaivedBelowMinor, $rule->capMinor]);
        self::assertFalse($this->settings->rule(Gateway::Flutterwave, Currency::NGN)->enabled, 'other gateways are untouched');

        self::assertSame([AuditEventType::PAYMENT_FEE_CHANGED], $this->audit->types());
        self::assertSame([
            'actor' => self::CATALOGUE,
            'gateway' => 'paystack',
            'currency' => 'ngn',
            'was' => 'off.0.0.none.none',
            'now' => 'on.150.10000.250000.200000',
        ], $this->audit->events[0]->details);

        $row = $this->admin->overview(self::CATALOGUE, AuditFixtures::client())['settings'][0];
        self::assertTrue($row['enabled']);
        self::assertSame('2026-12-08T12:00:00+00:00', $row['updated_at']);
        self::assertSame([[500_000, 17_767], [2_000_000, 40_610], [10_000_000, 162_437]], array_map(static fn (array $e): array => [$e['amount'], $e['fee']], $row['examples']));
    }

    public function testAWrongCodeIsRefusedAndAudited(): void
    {
        try {
            $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input(['code' => '654321']));
            self::fail('a wrong code must be refused');
        } catch (PaymentFeeChangeRefused $e) {
            self::assertSame(PaymentFeeChangeRefused::STEP_UP, $e->reason);
        }
        self::assertSame([AuditEventType::PAYMENT_FEE_CHANGE_REFUSED], $this->audit->types());
        self::assertSame([], $this->settings->rows);
    }

    public function testCodeTriesAreLimited(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            try {
                $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input(['code' => '000000']));
            } catch (PaymentFeeChangeRefused) {
            }
        }
        $this->expectExceptionObject(new PaymentFeeChangeRefused(PaymentFeeChangeRefused::THROTTLED, 900));
        $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalid(): iterable
    {
        yield 'unknown gateway' => [['gateway' => 'stripe']];
        yield 'currency not collected' => [['currency' => 'USD']];
        yield 'unknown currency' => [['currency' => 'XXX']];
        yield 'percent as string' => [['percent_bp' => '150']];
        yield 'enabled as int' => [['enabled' => 1]];
        yield 'percent over 5%' => [['percent_bp' => 501]];
        yield 'flat too large' => [['flat_minor' => 50_001]];
        yield 'zero cap' => [['cap_minor' => 0]];
        yield 'waiver as float' => [['flat_waived_below_minor' => 1.5]];
        yield 'extra field' => [['note' => 'x']];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalid')]
    public function testInvalidInputIsRefused(array $overrides): void
    {
        try {
            $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input($overrides));
            self::fail('invalid input must be refused');
        } catch (PaymentFeeChangeRefused $e) {
            self::assertSame(PaymentFeeChangeRefused::INVALID, $e->reason);
        }
        self::assertSame([], $this->settings->rows);
    }

    public function testAMissingFieldIsRefused(): void
    {
        $input = self::input();
        unset($input['cap_minor']);

        $this->expectExceptionObject(new PaymentFeeChangeRefused(PaymentFeeChangeRefused::INVALID));
        $this->admin->change(self::CATALOGUE, AuditFixtures::client(), $input);
    }

    public function testNullWaiverAndCapAreAllowed(): void
    {
        $this->admin->change(self::CATALOGUE, AuditFixtures::client(), self::input(['flat_waived_below_minor' => null, 'cap_minor' => null]));

        $rule = $this->settings->rule(Gateway::Paystack, Currency::NGN);
        self::assertNull($rule->flatWaivedBelowMinor);
        self::assertNull($rule->capMinor);
        self::assertSame('on.150.10000.none.none', $this->audit->events[0]->details['now']);
    }

    public function testFinanceReadsButCannotChangeAndSupportCannotRead(): void
    {
        self::assertFalse($this->admin->overview(self::FINANCE, AuditFixtures::client())['can_manage']);

        try {
            $this->admin->change(self::FINANCE, AuditFixtures::client(), self::input());
            self::fail('Finance has no catalogue.manage');
        } catch (StaffPermissionDenied) {
        }
        self::assertSame([], $this->settings->rows);

        $this->expectException(StaffPermissionDenied::class);
        $this->admin->overview(self::SUPPORT, AuditFixtures::client());
    }
}
