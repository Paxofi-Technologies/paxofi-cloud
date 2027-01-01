<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\PaymentGateways;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\ListedPayment;
use PaxofiCloud\Domain\Money\DecimalAmount;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Reconciliation\Difference;
use PaxofiCloud\Domain\Reconciliation\DifferenceKind;
use PaxofiCloud\Domain\Reconciliation\Source;

/**
 * Compares the gateways' successful payments of the last three days with ours
 * (THREAT-MODEL-RECONCILIATION.md RC-2 to RC-4). In the payments worker, one
 * page a call, so checkouts never wait for it. It moves no money: a payment we
 * missed only becomes due for its ordinary check.
 */
final class PaymentReconciliation
{
    public const int DAYS = 3;
    public const int MAX_PAGES = 200;
    /** A younger attempt is left to its own checks (PY-11). */
    private const int USUAL_SECONDS = 3600;
    /** A payment booked just now may be missing from a list read a moment ago. */
    private const int JUST_BOOKED_SECONDS = 600;
    private const int SECOND_NIGHT_SECONDS = 43_200;
    private const array SETTLED = ['succeeded', 'amount_mismatch', 'refunded', 'partially_refunded'];

    private ?Gateway $reading = null;
    private \DateTimeImmutable $startedAt;
    private int $page = 1;
    /** @var array<string, ListedPayment> by the gateway's number */
    private array $listed = [];

    public function __construct(
        private readonly OurPayments $payments,
        private readonly PaymentGateways $gateways,
        private readonly ReconciliationStore $store,
        private readonly NightlyRun $night,
        private readonly Clock $clock,
    ) {
        $this->startedAt = $clock->now();
    }

    /** @return int 1 while a comparison is going on */
    public function runOnce(): int
    {
        if ($this->reading === null) {
            if (!$this->night->looks(Area::Payments)) {
                return 0;
            }
            $gateways = $this->payments->gateways();
            $sources = array_map(self::source(...), $gateways);
            $this->closeSettled($gateways);
            $due = $this->night->due(Area::Payments, $sources);
            if ($due === null) {
                return 0;
            }
            $this->reading = Gateway::from($due->id);
            $this->startedAt = $this->clock->now();
            $this->page = 1;
            $this->listed = [];
        }
        $gateway = $this->reading;
        try {
            $page = $this->gateways->for($gateway)->successfulPayments($this->from(), $this->startedAt, $this->page);
        } catch (GatewayUnavailable $e) {
            $this->stop($gateway, $e->reason);

            return 1;
        } catch (\Throwable) {
            // Never the message: it may quote a gateway body (PY-19).
            $this->stop($gateway, 'error');

            return 1;
        }
        if ($page === []) {
            $this->reading = null;
            $this->night->completed(self::source($gateway), $this->compare($gateway), $this->startedAt);

            return 1;
        }
        $before = count($this->listed);
        foreach ($page as $payment) {
            $this->listed[$payment->gatewayTransactionId] = $payment;
        }
        if (count($this->listed) === $before) {
            // The same page again: the rest cannot be read, so nothing is known (RC-T2).
            $this->stop($gateway, 'malformed');
        } elseif (++$this->page > self::MAX_PAGES) {
            $this->stop($gateway, 'too_many');
        }

        return 1;
    }

    private function stop(Gateway $gateway, string $code): void
    {
        $this->reading = null;
        $this->listed = [];
        $this->night->failed(self::source($gateway), $code);
    }

    private function from(): \DateTimeImmutable
    {
        return $this->startedAt->modify('-' . self::DAYS . ' days');
    }

    private function compare(Gateway $gateway): Comparison
    {
        $now = $this->clock->now();
        $references = [];
        foreach ($this->listed as $payment) {
            if (PaymentReference::tryFrom($payment->reference) !== null) {
                $references[] = $payment->reference;
            }
        }
        $ours = $this->payments->byReference($gateway, array_values(array_unique($references)));
        $known = $this->store->unsolved(self::source($gateway), DifferenceKind::PaymentMissed);
        $found = [];
        foreach ($this->listed as $payment) {
            $theirs = self::amount($payment->amount);
            $transaction = 'transaction ' . $payment->gatewayTransactionId;
            if (PaymentReference::tryFrom($payment->reference) === null) {
                // PAYMENTS BT-11: a bank transfer we credited is ours; one we have not is checked like a webhook would have it checked.
                if (!$this->payments->transfer($gateway, $payment->gatewayTransactionId, $payment->reference, $now)) {
                    $found[] = new Difference(DifferenceKind::PaymentNotOurs, $transaction, 'no such payment', $theirs);
                }
                continue;
            }
            $attempt = $ours[$payment->reference] ?? null;
            if ($attempt === null) {
                $found[] = new Difference(DifferenceKind::PaymentUnknown, $payment->reference, 'no such payment', $theirs);
                continue;
            }
            if (!in_array($attempt['state'], self::SETTLED, true)) {
                if (in_array($attempt['state'], ['failed', 'abandoned'], true) || $now->getTimestamp() - $attempt['created_at']->getTimestamp() >= self::USUAL_SECONDS) {
                    $since = $known[$payment->reference] ?? $now;
                    $due = $this->payments->checkNow($attempt['id'], $now);
                    $found[] = new Difference(DifferenceKind::PaymentMissed, $payment->reference, $attempt['state'], $theirs, critical: !$due || $now->getTimestamp() - $since->getTimestamp() >= self::SECOND_NIGHT_SECONDS);
                }
                continue;
            }
            if ($attempt['transaction'] !== $payment->gatewayTransactionId) {
                $found[] = new Difference(DifferenceKind::PaymentTwice, $payment->reference . ', ' . $transaction, 'transaction ' . ($attempt['transaction'] ?? 'unknown'), $theirs);
                continue;
            }
            $booked = $attempt['paid_minor'] === null || $attempt['paid_currency'] === null ? null : Money::of($attempt['paid_minor'], $attempt['paid_currency']);
            if (self::amount($booked) !== $theirs) {
                $found[] = new Difference(DifferenceKind::PaymentAmount, $payment->reference, self::amount($booked), $theirs);
            }
        }
        foreach ($this->payments->booked($gateway, $this->from(), $this->startedAt->modify('-' . self::JUST_BOOKED_SECONDS . ' seconds')) as $attempt) {
            if (!isset($this->listed[$attempt['transaction'] ?? ''])) {
                $found[] = new Difference(DifferenceKind::PaymentNotThere, $attempt['reference'], $attempt['paid_minor'] === null || $attempt['paid_currency'] === null ? 'paid' : self::amount(Money::of($attempt['paid_minor'], $attempt['paid_currency'])), 'not a success');
            }
        }
        $compared = count($this->listed);
        $this->listed = [];

        // Payments leave the three days, so one that is not found again is not solved (RC-9).
        return new Comparison($found, $compared, closesOthers: false);
    }

    /**
     * RC-3: a missed payment is solved once its ordinary check settled it.
     *
     * @param list<Gateway> $gateways
     */
    private function closeSettled(array $gateways): void
    {
        foreach ($gateways as $gateway) {
            $source = self::source($gateway);
            $open = array_map(strval(...), array_keys($this->store->unsolved($source, DifferenceKind::PaymentMissed)));
            if ($open === []) {
                continue;
            }
            $settled = array_filter($this->payments->byReference($gateway, $open), static fn (array $attempt): bool => in_array($attempt['state'], self::SETTLED, true));
            if ($settled !== []) {
                $this->store->solvedThemselves($source, DifferenceKind::PaymentMissed, array_column($settled, 'reference'), $this->clock->now());
            }
        }
    }

    private static function source(Gateway $gateway): Source
    {
        return new Source($gateway->value, Area::Payments, ucfirst($gateway->value));
    }

    private static function amount(?Money $amount): string
    {
        return $amount === null ? 'another currency' : DecimalAmount::toText($amount) . ' ' . $amount->currency->value;
    }
}
