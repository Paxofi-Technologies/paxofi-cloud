<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\BillingStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\CreditTopUpStore;
use PaxofiCloud\Application\Contracts\DuplicateIdempotencyKey;
use PaxofiCloud\Application\Contracts\PaymentAttemptStore;
use PaxofiCloud\Application\Contracts\PaymentFeeSettingsStore;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Domain\Identity\CustomerPermission;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Payments\TopUpLimits;

/**
 * Topping up account credit (THREAT-MODEL-PAYMENTS.md §18, TF-1 to
 * TF-7, TF-12). The web tier only records what the customer asked for and an
 * `initiated` payment attempt; from there the payment goes the same way as
 * one for an invoice, and credit is added only by PaymentVerifier. The
 * amount is the customer's choice within TF-3; the currency, the fee and the
 * total are ours.
 *
 * @phpstan-import-type TopUpRow from CreditTopUpStore
 */
final readonly class CreditTopUps
{
    private const string KEY = '/^[A-Za-z0-9_-]{16,64}$/';
    private const int HISTORY = 50;

    /** @param 'dev'|'staging'|'prod' $environment */
    public function __construct(
        private CreditTopUpStore $topUps,
        private PaymentAttemptStore $attempts,
        private BillingStore $billing,
        private PaymentFeeSettingsStore $fees,
        private SwitchReader $switches,
        private AuditTrail $audit,
        private Clock $clock,
        private string $environment,
        private TopUpLimitAlert $alert,
    ) {
    }

    /**
     * What the "Top up" window may offer. With an amount, each gateway's
     * fee and total for it (TF-7); they are worked out again at start().
     *
     * @return array{enabled: bool, currency: string, credit: int, on_hold: bool, minimum: int, maximum: int, gateways: list<string>, fees: list<array{gateway: string, fee: int, total: int}>}
     * @throws PaymentRefused
     */
    public function options(string $identityId, string $accountId, ?int $amountMinor): array
    {
        $this->authorise($identityId, $accountId);
        $currency = $this->currency($accountId);
        $limits = TopUpLimits::for($currency);
        $standing = $this->topUps->standing($accountId, $currency, $this->clock->now());
        $enabled = $this->switches->isOn(OperatingSwitch::TopUp);
        $gateways = $enabled ? $this->offered($currency) : [];
        $fees = [];
        if ($amountMinor !== null && $amountMinor >= $limits->minimum && $amountMinor <= $limits->maximum) {
            $credit = new Money($amountMinor, $currency);
            foreach ($gateways as $gateway) {
                $fee = $this->fees->rule($gateway, $currency)->feeFor($credit);
                $fees[] = ['gateway' => $gateway->value, 'fee' => $fee->minorUnits, 'total' => $credit->add($fee)->minorUnits];
            }
        }

        return [
            'enabled' => $enabled,
            'currency' => $currency->value,
            'credit' => $standing->credit,
            'on_hold' => $standing->onHold,
            'minimum' => $limits->minimum,
            'maximum' => $standing->room,
            'gateways' => array_map(static fn (Gateway $g): string => $g->value, $gateways),
            'fees' => $fees,
        ];
    }

    /**
     * Starts a top-up. The same Idempotency-Key with the same amount and
     * gateway answers with the first payment; with anything else it is
     * refused.
     *
     * @return array{payment_id: string, replayed: bool}
     * @throws PaymentRefused
     */
    public function start(string $identityId, string $accountId, int $amountMinor, string $gatewayName, string $idempotencyKey, ClientContext $client): array
    {
        if (preg_match(self::KEY, $idempotencyKey) !== 1) {
            throw new PaymentRefused(PaymentRefused::KEY_INVALID);
        }
        $this->authorise($identityId, $accountId);
        $requestHash = hash('sha256', 'topup|' . $amountMinor . '|' . $gatewayName);
        // A repeat is answered even when the switch went off meanwhile (TF-12: what was started goes on).
        $previous = $this->attempts->findByIdempotencyKey($accountId, $idempotencyKey);
        if ($previous !== null) {
            return self::replay($previous, $requestHash);
        }
        if (!$this->switches->isOn(OperatingSwitch::TopUp)) {
            throw new PaymentRefused(PaymentRefused::TOP_UP_OFF);
        }
        $currency = $this->currency($accountId);
        $limits = TopUpLimits::for($currency);
        if ($amountMinor < $limits->minimum || $amountMinor > $limits->maximum) {
            throw new PaymentRefused(PaymentRefused::TOP_UP_AMOUNT);
        }
        $gateway = Gateway::tryFrom($gatewayName);
        if ($gateway === null || !in_array($gateway, $this->offered($currency), true)) {
            throw new PaymentRefused(PaymentRefused::GATEWAY_UNAVAILABLE);
        }
        $credit = new Money($amountMinor, $currency);
        $now = $this->clock->now();
        $topUp = new NewCreditTopUp(
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
            PaymentReference::generate($now),
            $accountId,
            $identityId,
            $gateway,
            $credit,
            $this->fees->rule($gateway, $currency)->feeFor($credit),
            $idempotencyKey,
            $requestHash,
            $now,
        );
        try {
            $this->topUps->create($topUp);
        } catch (DuplicateIdempotencyKey) {
            // A concurrent request with the same key won the race: answer with its payment.
            $previous = $this->attempts->findByIdempotencyKey($accountId, $idempotencyKey) ?? throw new PaymentRefused(PaymentRefused::KEY_REUSED);

            return self::replay($previous, $requestHash);
        } catch (PaymentRefused $e) {
            // PT-92: a limit reached is on record, so many small tries can be seen.
            $this->audit->record(AuditEventType::PAYMENT_TOP_UP_REFUSED, AuditEvent::FAILURE, $client, $identityId, $accountId, [
                'reason' => $e->reason,
                'gateway' => $gateway->value,
                'amount_minor' => $amountMinor,
                'currency' => strtolower($currency->value),
            ]);
            if ($e->reason === PaymentRefused::TOO_MANY) {
                $this->alert->reached($accountId);
            }
            throw $e;
        }
        $this->audit->record(AuditEventType::PAYMENT_STARTED, AuditEvent::SUCCESS, $client, $identityId, $accountId, [
            'payment' => $topUp->attemptId,
            'topup' => $topUp->id,
            'gateway' => $gateway->value,
            'amount_minor' => $credit->minorUnits + $topUp->fee->minorUnits,
            'fee_minor' => $topUp->fee->minorUnits,
            'currency' => strtolower($currency->value),
        ]);

        return ['payment_id' => $topUp->attemptId, 'replayed' => false];
    }

    /**
     * TF-8: what the account added, newest first, for Billing. Tries that
     * came to nothing are left out.
     *
     * @return list<TopUpRow>
     */
    public function history(string $accountId): array
    {
        return $this->topUps->recent($accountId, self::HISTORY);
    }

    /** @throws PaymentRefused */
    private function authorise(string $identityId, string $accountId): void
    {
        if (!$this->billing->may($identityId, $accountId, CustomerPermission::PaymentsMake)) {
            throw new PaymentRefused(PaymentRefused::NOT_OWNER);
        }
    }

    /** @throws PaymentRefused */
    private function currency(string $accountId): Currency
    {
        return ($this->billing->find($accountId) ?? throw new PaymentRefused(PaymentRefused::BILLING_DETAILS))->currency;
    }

    /** @return list<Gateway> */
    private function offered(Currency $currency): array
    {
        return array_values(array_filter(
            $this->attempts->connectedGateways($this->environment),
            static fn (Gateway $g): bool => $g->collects($currency),
        ));
    }

    /**
     * @param array{id: string, request_hash: string} $previous
     * @return array{payment_id: string, replayed: bool}
     * @throws PaymentRefused
     */
    private static function replay(array $previous, string $requestHash): array
    {
        if (!hash_equals($previous['request_hash'], $requestHash)) {
            throw new PaymentRefused(PaymentRefused::KEY_REUSED);
        }

        return ['payment_id' => $previous['id'], 'replayed' => true];
    }
}
