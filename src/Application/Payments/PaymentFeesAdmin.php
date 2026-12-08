<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\PaymentFeeSettingsStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentFeeRule;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The admin Payment fees page (THREAT-MODEL-PAYMENTS.md PY-20, PT-28).
 * `catalogue.view` reads; a change needs `catalogue.manage` plus a fresh
 * authenticator code, at most 5 tries per 15 minutes (the DX-11 rule). Every
 * change is audited with the old and new values. Only gateway and currency
 * pairs we collect in are shown.
 */
final readonly class PaymentFeesAdmin
{
    /** Invoice amounts the page uses to show what a setting would charge. */
    public const array EXAMPLES = [500_000, 2_000_000, 10_000_000];
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    private const array FIELDS = ['gateway', 'currency', 'enabled', 'percent_bp', 'flat_minor', 'flat_waived_below_minor', 'cap_minor', 'code'];

    /** @param \Closure(string, string, ClientContext): bool $verifyCode staff ID, authenticator or recovery code, client (§6.28) */
    public function __construct(
        private StaffAuthorizer $authorizer,
        private PaymentFeeSettingsStore $settings,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @return array{
     *     can_manage: bool,
     *     limits: array{max_percent_bp: int, max_flat_minor: int, max_waived_below_minor: int, max_cap_minor: int},
     *     settings: list<array{gateway: string, gateway_label: string, currency: string, enabled: bool, percent_bp: int, flat_minor: int,
     *         flat_waived_below_minor: ?int, cap_minor: ?int, updated_at: ?string, examples: list<array{amount: int, fee: int}>}>
     * }
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client): array
    {
        $principal = $this->authorizer->authorize($staffId, Permission::CatalogueView, $client);
        $updated = [];
        foreach ($this->settings->all() as $row) {
            $updated[$row['gateway']->value . '|' . $row['currency']->value] = $row['updated_at']->format(\DATE_ATOM);
        }
        $settings = [];
        foreach (Gateway::cases() as $gateway) {
            foreach (Currency::cases() as $currency) {
                if (!$gateway->collects($currency)) {
                    continue;
                }
                $rule = $this->settings->rule($gateway, $currency);
                $settings[] = [
                    'gateway' => $gateway->value,
                    'gateway_label' => $gateway->label(),
                    'currency' => $currency->value,
                    'enabled' => $rule->enabled,
                    'percent_bp' => $rule->percentBp,
                    'flat_minor' => $rule->flatMinor,
                    'flat_waived_below_minor' => $rule->flatWaivedBelowMinor,
                    'cap_minor' => $rule->capMinor,
                    'updated_at' => $updated[$gateway->value . '|' . $currency->value] ?? null,
                    'examples' => array_map(
                        static fn (int $amount): array => ['amount' => $amount, 'fee' => $rule->feeFor(new Money($amount, $currency))->minorUnits],
                        self::EXAMPLES,
                    ),
                ];
            }
        }

        return [
            'can_manage' => $principal->can(Permission::CatalogueManage),
            'limits' => [
                'max_percent_bp' => PaymentFeeRule::MAX_PERCENT_BP,
                'max_flat_minor' => PaymentFeeRule::MAX_FLAT_MINOR,
                'max_waived_below_minor' => PaymentFeeRule::MAX_WAIVED_BELOW_MINOR,
                'max_cap_minor' => PaymentFeeRule::MAX_CAP_MINOR,
            ],
            'settings' => $settings,
        ];
    }

    /**
     * @param array<array-key, mixed> $input gateway, currency, enabled, percent_bp, flat_minor, flat_waived_below_minor, cap_minor, code
     * @throws PaymentFeeChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function change(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::CatalogueManage, $client);
        $retry = $this->limiter->hit('staff:payment_fees:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        if ($retry > 0) {
            throw new PaymentFeeChangeRefused(PaymentFeeChangeRefused::THROTTLED, $retry);
        }
        $code = $input['code'] ?? null;
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            $this->audit->record(AuditEventType::PAYMENT_FEE_CHANGE_REFUSED, AuditEvent::FAILURE, $client, details: ['actor' => $staffId, 'reason' => PaymentFeeChangeRefused::STEP_UP]);

            throw new PaymentFeeChangeRefused(PaymentFeeChangeRefused::STEP_UP);
        }
        $keys = array_keys($input);
        sort($keys);
        $expected = self::FIELDS;
        sort($expected);
        if ($keys !== $expected) {
            throw new PaymentFeeChangeRefused(PaymentFeeChangeRefused::INVALID);
        }
        $gateway = is_string($input['gateway']) ? Gateway::tryFrom($input['gateway']) : null;
        $currency = is_string($input['currency']) ? Currency::tryFrom($input['currency']) : null;
        if ($gateway === null || $currency === null || !$gateway->collects($currency)) {
            throw new PaymentFeeChangeRefused(PaymentFeeChangeRefused::INVALID);
        }
        $rule = self::rule($input);
        $before = $this->settings->rule($gateway, $currency);
        $this->settings->save($gateway, $currency, $rule, $staffId, $this->clock->now());
        $this->audit->record(AuditEventType::PAYMENT_FEE_CHANGED, AuditEvent::SUCCESS, $client, details: [
            'actor' => $staffId,
            'gateway' => $gateway->value,
            'currency' => strtolower($currency->value),
            'was' => self::code($before),
            'now' => self::code($rule),
        ]);
    }

    /**
     * A setting as one short audit code (audit details hold at most 8 fixed
     * codes): on|off.percent_bp.flat_minor.waived_below_minor.cap_minor, with
     * "none" for an empty optional value, e.g. on.150.10000.250000.none.
     */
    private static function code(PaymentFeeRule $rule): string
    {
        return implode('.', [
            $rule->enabled ? 'on' : 'off',
            (string) $rule->percentBp,
            (string) $rule->flatMinor,
            $rule->flatWaivedBelowMinor === null ? 'none' : (string) $rule->flatWaivedBelowMinor,
            $rule->capMinor === null ? 'none' : (string) $rule->capMinor,
        ]);
    }

    /** @param array<array-key, mixed> $input */
    private static function rule(array $input): PaymentFeeRule
    {
        $enabled = $input['enabled'];
        $percent = $input['percent_bp'];
        $flat = $input['flat_minor'];
        $waived = $input['flat_waived_below_minor'];
        $cap = $input['cap_minor'];
        if (!is_bool($enabled) || !is_int($percent) || !is_int($flat) || ($waived !== null && !is_int($waived)) || ($cap !== null && !is_int($cap))) {
            throw new PaymentFeeChangeRefused(PaymentFeeChangeRefused::INVALID);
        }
        try {
            return new PaymentFeeRule($enabled, $percent, $flat, $waived, $cap);
        } catch (\InvalidArgumentException) {
            throw new PaymentFeeChangeRefused(PaymentFeeChangeRefused::INVALID);
        }
    }
}
