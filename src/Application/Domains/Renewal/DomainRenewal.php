<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Renewal;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Checkout\Checkout;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Contracts\BillingStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DuplicateIdempotencyKey;
use PaxofiCloud\Application\Contracts\ExclusiveLock;
use PaxofiCloud\Application\Contracts\OrderStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\TaxRateStore;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Extensions\RenewalQuote;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Domains\RenewalWindow;
use PaxofiCloud\Domain\Domains\RestoreOffer;
use PaxofiCloud\Domain\Identity\CustomerPermission;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;

/**
 * Renewing a registered domain for one year (THREAT-MODEL-PROVISIONING.md
 * §4.18, PV-140 to PV-143). The domain is read by id and the caller's account;
 * the price is the holding registrar's renew price, plus the grace fee during
 * grace; the order is placed under a named lock per domain, so only one
 * renewal is open at a time. Nothing about price, registrar or period comes
 * from the client.
 */
final readonly class DomainRenewal
{
    public const int YEARS = 1;
    /** PV-149, R-33: production registrars whose real renew call has shipped. A code list, not a setting. */
    public const array PRODUCTION_RENEWS = ['domainnameapi', 'namecheap', 'spaceship', 'dynadot', 'go54'];
    /** PV-159, PV-192, PV-200: registrars that renew only before expiry (reactivation or a late fee after it), with a day's margin for R-34. */
    public const array RENEWS_BEFORE_EXPIRY_ONLY = RestoreOffer::RENEWS_BEFORE_EXPIRY_ONLY;
    private const string BEFORE_EXPIRY_MARGIN = '-1 day';
    private const string ID = '/^[a-f0-9]{32}$/';
    private const string KEY = '/^[A-Za-z0-9_-]{16,64}$/';

    /** @param list<string> $renewable PV-149: registrars with a renew adapter in this environment */
    public function __construct(
        private DomainPrivacyStore $domains,
        private ExtensionQuotes $quotes,
        private BillingStore $billing,
        private TaxRateStore $taxes,
        private OrderStore $orders,
        private ExclusiveLock $lock,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
        private string $termsVersion,
        private array $renewable,
    ) {
    }

    /**
     * PV-149: outside production every registrar that can register is simulated, so all of them renew.
     *
     * @return list<string>
     */
    public static function renewableIn(string $appEnv): array
    {
        return $appEnv === 'production' ? self::PRODUCTION_RENEWS : RegistrarChoice::REGISTERS;
    }

    /**
     * What renewing would cost and give (PV-148). A domain that cannot be
     * renewed is still answered, with `renewable: false` and the reason.
     *
     * @return array<string, mixed>
     * @throws DomainRenewalRefused
     */
    public function quote(string $accountId, string $domainId): array
    {
        $domain = $this->domain($accountId, $domainId);
        $billing = $this->billing->find($accountId) ?? throw new DomainRenewalRefused(DomainRenewalRefused::BILLING_REQUIRED);
        $now = $this->clock->now();
        [$reason, $priced] = $this->assess($domain, $billing->currency, $now, $this->taxes->inForce($billing->details->country, $now));
        $state = RenewalWindow::state($domain->windowExpiry(), $domain->graceDays, $now, $domain->redemptionDays);
        $answer = [
            'domain_id' => $domain->id,
            'domain' => $domain->name,
            'state' => $state,
            // PV-305: the earlier of ours and a recent registrar date.
            'expires_at' => $domain->windowExpiry()->format(\DATE_ATOM),
            'grace_ends_at' => RenewalWindow::graceEnds($domain->windowExpiry(), $domain->graceDays)->format(\DATE_ATOM),
            'redemption_ends_at' => RenewalWindow::redemptionEnds($domain->windowExpiry(), $domain->graceDays, $domain->redemptionDays)->format(\DATE_ATOM),
            'renewable' => $reason === null,
            'reason' => $reason,
            'renewal_order' => $domain->openRenewal?->toArray(),
            'years' => self::YEARS,
            'new_expires_at' => RenewalWindow::renewedUntil($domain->expiresAt, self::YEARS)->format(\DATE_ATOM),
            'currency' => $billing->currency->value,
            'terms_version' => $this->termsVersion,
        ];
        if ($priced !== null) {
            $answer += [
                'price' => $priced['renew'],
                'grace_fee' => $priced['fee'],
                'subtotal' => $priced['price'],
                'tax' => ['name' => $priced['tax_name'], 'rate_bp' => $priced['tax_bp'], 'amount' => $priced['tax']],
                'total' => $priced['price'] + $priced['tax'],
            ];
        }

        return $answer;
    }

    /**
     * @return array{order_id: string, order_number: string, invoice_number: string, replayed: bool}
     * @throws DomainRenewalRefused
     */
    public function place(string $identityId, string $accountId, string $domainId, bool $acceptTerms, string $idempotencyKey, ClientContext $client): array
    {
        if (preg_match(self::KEY, $idempotencyKey) !== 1) {
            throw new DomainRenewalRefused(DomainRenewalRefused::KEY_INVALID);
        }
        if (!$this->billing->may($identityId, $accountId, CustomerPermission::OrdersPlace)) {
            throw new DomainRenewalRefused(DomainRenewalRefused::NOT_ALLOWED);
        }
        if (preg_match(self::ID, $domainId) !== 1) {
            throw new DomainRenewalRefused(DomainRenewalRefused::NOT_FOUND);
        }
        $requestHash = hash('sha256', 'renew|' . $domainId);
        $previous = $this->orders->findByIdempotencyKey($accountId, $idempotencyKey);
        if ($previous !== null) {
            return $this->replay($accountId, $previous, $requestHash);
        }
        if (!$acceptTerms) {
            throw new DomainRenewalRefused(DomainRenewalRefused::TERMS_REQUIRED);
        }
        // PV-140: the same hourly order limit as checkout.
        $retry = $this->limiter->hit('checkout:order:' . hash('sha256', $accountId), Checkout::ORDERS_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new DomainRenewalRefused(DomainRenewalRefused::TOO_MANY, $retry);
        }
        // PV-143: the open-renewal check and the insert run under one lock per domain.
        $lockName = 'renew:' . $domainId;
        if (!$this->lock->acquire($lockName)) {
            throw new DomainRenewalRefused(DomainRenewalRefused::BUSY, 2);
        }
        try {
            return $this->placeLocked($identityId, $accountId, $domainId, $idempotencyKey, $requestHash, $client, $this->termsVersion, null);
        } finally {
            $this->lock->release($lockName);
        }
    }

    /**
     * PV-236: whether auto-renew can be offered for the domain now: the
     * holding registrar has a renew call here, and online renewal is still
     * offered for the current term. An open renewal order or the term limit
     * do not stop it being turned on; the run checks everything again.
     */
    public function autoRenewOffered(OwnedDomain $domain): bool
    {
        $now = $this->clock->now();
        $state = RenewalWindow::state($domain->windowExpiry(), $domain->graceDays, $now, $domain->redemptionDays);

        return $this->reason($domain, $this->renewalQuote($domain), $now, $state, true) === null;
    }

    /**
     * An automatic renewal order (THREAT-MODEL-PROVISIONING.md PV-238, PV-239),
     * placed for the identity that turned auto-renew on, with the terms
     * version they accepted. The price comes from the same assessment as a
     * manual renewal at this moment, under the same per-domain lock;
     * `$affordable` is asked with the whole total before anything is placed,
     * so a short balance uses no order or invoice number. One order at most
     * per domain, term and UTC day: the idempotency key is derived from them.
     *
     * @param \Closure(Money): bool $affordable
     * @return array{order_id: string, order_number: string, invoice_number: string, replayed: bool}
     * @throws DomainRenewalRefused
     */
    public function placeAutomatic(string $identityId, string $accountId, string $domainId, string $termsVersion, \Closure $affordable): array
    {
        $domain = $this->domain($accountId, $domainId);
        $day = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        $key = 'auto-renew-' . substr(hash('sha256', $domain->id . '|' . $domain->expiresAt->format('U') . '|' . $day), 0, 40);
        $requestHash = hash('sha256', 'renew|' . $domainId);
        $previous = $this->orders->findByIdempotencyKey($accountId, $key);
        if ($previous !== null) {
            return $this->replay($accountId, $previous, $requestHash);
        }
        $lockName = 'renew:' . $domainId;
        if (!$this->lock->acquire($lockName)) {
            throw new DomainRenewalRefused(DomainRenewalRefused::BUSY, 2);
        }
        try {
            return $this->placeLocked($identityId, $accountId, $domainId, $key, $requestHash, ClientContext::ip('0.0.0.0'), $termsVersion, $affordable);
        } finally {
            $this->lock->release($lockName);
        }
    }

    /**
     * @param (\Closure(Money): bool)|null $affordable set for an automatic renewal (PV-239)
     * @return array{order_id: string, order_number: string, invoice_number: string, replayed: bool}
     * @throws DomainRenewalRefused
     */
    private function placeLocked(string $identityId, string $accountId, string $domainId, string $idempotencyKey, string $requestHash, ClientContext $client, string $termsVersion, ?\Closure $affordable): array
    {
        $domain = $this->domain($accountId, $domainId);
        $billing = $this->billing->find($accountId) ?? throw new DomainRenewalRefused(DomainRenewalRefused::BILLING_REQUIRED);
        $now = $this->clock->now();
        $tax = $this->taxes->inForce($billing->details->country, $now);
        [$reason, $priced] = $this->assess($domain, $billing->currency, $now, $tax);
        if ($reason !== null || $priced === null) {
            throw new DomainRenewalRefused($reason ?? DomainRenewalRefused::UNAVAILABLE);
        }
        if ($affordable !== null && !$affordable(new Money($priced['price'] + $priced['tax'], $billing->currency))) {
            throw new DomainRenewalRefused(DomainRenewalRefused::INSUFFICIENT_CREDIT);
        }
        $quote = $priced['quote'];
        $line = new NewOrderLine(
            $domain->name,
            $priced['price'],
            $priced['tax'],
            $priced['price'],
            $quote->registrar,
            $quote->renewCost->minor,
            $quote->renewCost->currency->value,
            $quote->rateSetId,
            renewsDomainId: $domain->id,
        );
        $order = new NewOrder(
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
            $accountId,
            $identityId,
            $billing->currency,
            $tax,
            $billing->details,
            null,
            false,
            $termsVersion,
            $idempotencyKey,
            $requestHash,
            $now,
            $now->modify('+' . Checkout::EXPIRES_AFTER_SECONDS . ' seconds'),
            [$line],
        );
        try {
            $numbers = $this->orders->place($order);
        } catch (DuplicateIdempotencyKey) {
            $previous = $this->orders->findByIdempotencyKey($accountId, $idempotencyKey) ?? throw new DomainRenewalRefused(DomainRenewalRefused::KEY_REUSED);

            return $this->replay($accountId, $previous, $requestHash);
        }
        // PV-244: an automatic renewal says so in place of `flagged`, which is always false for a renewal (audit details hold 8 fields).
        $this->audit->record(AuditEventType::ORDER_PLACED, AuditEvent::SUCCESS, $client, $identityId, $accountId, [
            'order' => $order->orderId,
            'lines' => 1,
            'total_minor' => $line->totalMinor(),
            'currency' => strtolower($billing->currency->value),
        ] + ($affordable === null ? ['flagged' => false] : ['via' => 'auto_renew']) + [
            'kind' => 'domain_renew',
            'domain_id' => $domain->id,
            'grace_fee_minor' => $priced['fee'],
        ]);

        return ['order_id' => $order->orderId, 'order_number' => $numbers['order_number'], 'invoice_number' => $numbers['invoice_number'], 'replayed' => false];
    }

    /**
     * The first reason renewal is not possible, or null, and the price when it can be worked out.
     *
     * @return array{0: ?string, 1: array{quote: RenewalQuote, renew: int, fee: int, price: int, tax: int, tax_name: string, tax_bp: int}|null}
     */
    private function assess(OwnedDomain $domain, Currency $currency, \DateTimeImmutable $now, TaxRate $tax): array
    {
        $state = RenewalWindow::state($domain->windowExpiry(), $domain->graceDays, $now, $domain->redemptionDays);
        $quote = $this->renewalQuote($domain);
        $priced = null;
        if ($quote !== null) {
            $renew = $quote->price($currency);
            $fee = $state === RenewalWindow::GRACE ? $quote->graceFee($currency) : 0;
            $price = $renew + $fee;
            $priced = [
                'quote' => $quote,
                'renew' => $renew,
                'fee' => $fee,
                'price' => $price,
                // Domain renewal is taxable like registration (BR-06, CD-22).
                'tax' => $tax->on(new Money($price, $currency))->minorUnits,
                'tax_name' => $tax->name,
                'tax_bp' => $tax->rate->value,
            ];
        }
        return [$this->reason($domain, $quote, $now, $state, false), $priced];
    }

    /** The first reason renewal is not possible, or null; `$offerOnly` asks only whether auto-renew can be offered (PV-236). */
    private function reason(OwnedDomain $domain, ?RenewalQuote $quote, \DateTimeImmutable $now, string $state, bool $offerOnly): ?string
    {
        return match (true) {
            // PV-306: the registrar no longer holds it; staff look first, so neither the customer nor auto-renew pays.
            $domain->goneAtRegistrar => DomainRenewalRefused::CONTACT_SUPPORT,
            // ED-14, E-08: it may have been renewed by hand at the registrar; nothing is sold on a date nobody confirmed.
            !$domain->expiryConfirmed() => DomainRenewalRefused::CONTACT_SUPPORT,
            !$offerOnly && $domain->openRenewal !== null => DomainRenewalRefused::PENDING,
            // PV-227: renewal ends with grace; redemption is a staff restore (PV-232).
            $state === RenewalWindow::REDEMPTION, $state === RenewalWindow::EXPIRED => DomainRenewalRefused::WINDOW_CLOSED,
            $quote === null => DomainRenewalRefused::UNAVAILABLE,
            in_array($domain->registrar, self::RENEWS_BEFORE_EXPIRY_ONLY, true) && $now >= $domain->windowExpiry()->modify(self::BEFORE_EXPIRY_MARGIN) => DomainRenewalRefused::UNAVAILABLE,
            !$offerOnly && !RenewalWindow::withinTermLimit(RenewalWindow::renewedUntil($domain->expiresAt, self::YEARS), $now) => DomainRenewalRefused::TERM_LIMIT,
            default => null,
        };
    }

    /** PV-149: the holding registrar's renew price, only where it has a renew call here. */
    private function renewalQuote(OwnedDomain $domain): ?RenewalQuote
    {
        return in_array($domain->registrar, $this->renewable, true) ? $this->quotes->renewalQuote($domain->tld(), $domain->registrar) : null;
    }

    /** @throws DomainRenewalRefused */
    private function domain(string $accountId, string $domainId): OwnedDomain
    {
        if (preg_match(self::ID, $domainId) !== 1) {
            throw new DomainRenewalRefused(DomainRenewalRefused::NOT_FOUND);
        }

        // PV-140: by id and the caller's account; another account's domain looks unknown.
        return $this->domains->find($accountId, $domainId) ?? throw new DomainRenewalRefused(DomainRenewalRefused::NOT_FOUND);
    }

    /**
     * @param array{id: string, request_hash: string} $previous
     * @return array{order_id: string, order_number: string, invoice_number: string, replayed: bool}
     * @throws DomainRenewalRefused
     */
    private function replay(string $accountId, array $previous, string $requestHash): array
    {
        if (!hash_equals($previous['request_hash'], $requestHash)) {
            throw new DomainRenewalRefused(DomainRenewalRefused::KEY_REUSED);
        }
        $order = $this->orders->find($accountId, $previous['id']) ?? throw new DomainRenewalRefused(DomainRenewalRefused::KEY_REUSED);

        return ['order_id' => $order['id'], 'order_number' => $order['number'], 'invoice_number' => $order['invoice_number'], 'replayed' => true];
    }
}
