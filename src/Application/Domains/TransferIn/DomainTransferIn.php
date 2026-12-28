<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferIn;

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
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Extensions\TransferQuote;
use PaxofiCloud\Application\Provisioning\Registration\DomainNames;
use PaxofiCloud\Domain\Identity\CustomerPermission;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/**
 * Transferring a domain in with its transfer code (THREAT-MODEL-PROVISIONING.md
 * §4.32, PV-258 to PV-264, PV-270). The price is the transfer price at the
 * registrar the DX-2 and DX-3 choice picks among those with a transfer call
 * here; the order is placed under a named lock per name, so only one transfer
 * of a name is open at a time; the code is sealed to the provider worker's
 * key before it is stored and is never kept in the clear. Nothing about price,
 * registrar or period comes from the client.
 */
final readonly class DomainTransferIn
{
    public const int YEARS = 1;
    /** PV-268, R-47: production registrars whose real transfer call has shipped. A code list, not a setting. */
    public const array PRODUCTION_TRANSFERS = [];
    /** PV-270: how far back the transfers list looks, and how many it shows. */
    public const int LIST_DAYS = 90;
    public const int LIST_LIMIT = 50;
    /** PV-261: printable ASCII without spaces, 6 to 64 characters. */
    private const string AUTH_CODE = '/^[\x21-\x7E]{6,64}$/';
    private const string KEY = '/^[A-Za-z0-9_-]{16,64}$/';

    /** @param list<string> $transferable PV-268: registrars with a transfer call in this environment */
    public function __construct(
        private DomainTransferInStore $transfers,
        private ExtensionQuotes $quotes,
        private BillingStore $billing,
        private TaxRateStore $taxes,
        private OrderStore $orders,
        private ExclusiveLock $lock,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
        private string $termsVersion,
        private array $transferable,
        private ?TransferCodeSealer $sealer,
    ) {
    }

    /**
     * PV-268: outside production every registrar that can register is simulated, so all of them take transfers.
     *
     * @return list<string>
     */
    public static function transferableIn(string $appEnv): array
    {
        return $appEnv === 'production' ? self::PRODUCTION_TRANSFERS : RegistrarChoice::REGISTERS;
    }

    /**
     * What transferring the name in would cost (PV-270). A name that cannot
     * be transferred is still answered, with `transferable: false` and the
     * reason.
     *
     * @return array<string, mixed>
     * @throws DomainTransferInRefused
     */
    public function quote(string $accountId, string $name): array
    {
        $domain = self::name($name);
        $billing = $this->billing->find($accountId) ?? throw new DomainTransferInRefused(DomainTransferInRefused::BILLING_REQUIRED);
        $tax = $this->taxes->inForce($billing->details->country, $this->clock->now());
        $quote = $this->transferQuote($domain);
        $reason = $this->reason($accountId, $domain, $quote);
        $answer = [
            'domain' => $domain,
            'transferable' => $reason === null,
            'reason' => $reason,
            'years' => self::YEARS,
            'currency' => $billing->currency->value,
            'terms_version' => $this->termsVersion,
        ];
        if ($quote !== null) {
            $price = $quote->price($billing->currency);
            $taxMinor = $tax->on(new Money($price, $billing->currency))->minorUnits;
            $answer += [
                'price' => $price,
                'tax' => ['name' => $tax->name, 'rate_bp' => $tax->rate->value, 'amount' => $taxMinor],
                'total' => $price + $taxMinor,
                'renewal_price' => $quote->renew($billing->currency),
                'privacy' => ['offered' => $quote->privacyOffered, 'by_registry' => $quote->privacyByRegistry],
            ];
        }

        return $answer;
    }

    /**
     * @return array{order_id: string, order_number: string, invoice_number: string, replayed: bool}
     * @throws DomainTransferInRefused
     */
    public function place(
        string $identityId,
        string $accountId,
        string $name,
        #[\SensitiveParameter] string $authCode,
        WhoisPrivacy $privacy,
        bool $publicConsent,
        bool $acceptTerms,
        string $idempotencyKey,
        ClientContext $client,
        bool $contactConsent = false,
    ): array {
        if (preg_match(self::KEY, $idempotencyKey) !== 1) {
            throw new DomainTransferInRefused(DomainTransferInRefused::KEY_INVALID);
        }
        if (!$this->billing->may($identityId, $accountId, CustomerPermission::OrdersPlace)) {
            throw new DomainTransferInRefused(DomainTransferInRefused::NOT_ALLOWED);
        }
        $domain = self::name($name);
        // PV-258: the code is not part of the hash, so a replay never depends on it and it is never stored in the clear.
        $requestHash = hash('sha256', 'transfer_in|' . $domain . '|' . $privacy->value);
        $previous = $this->orders->findByIdempotencyKey($accountId, $idempotencyKey);
        if ($previous !== null) {
            return $this->replay($accountId, $previous, $requestHash);
        }
        if (preg_match(self::AUTH_CODE, $authCode) !== 1) {
            throw new DomainTransferInRefused(DomainTransferInRefused::INVALID);
        }
        if (!$acceptTerms) {
            throw new DomainTransferInRefused(DomainTransferInRefused::TERMS_REQUIRED);
        }
        // PV-383: the contact goes to the new registrar and the registry.
        if (!$contactConsent) {
            throw new DomainTransferInRefused(DomainTransferInRefused::CONTACT_CONSENT_REQUIRED);
        }
        if ($privacy === WhoisPrivacy::Public && !$publicConsent) {
            throw new DomainTransferInRefused(DomainTransferInRefused::CONSENT_REQUIRED);
        }
        // PV-258: the same hourly order limit as checkout.
        $retry = $this->limiter->hit('checkout:order:' . hash('sha256', $accountId), Checkout::ORDERS_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new DomainTransferInRefused(DomainTransferInRefused::TOO_MANY, $retry);
        }
        // PV-263: the open-transfer check and the insert run under one lock per name.
        $lockName = 'transfer-in:' . substr(hash('sha256', $domain), 0, 48);
        if (!$this->lock->acquire($lockName)) {
            throw new DomainTransferInRefused(DomainTransferInRefused::BUSY, 2);
        }
        try {
            return $this->placeLocked($identityId, $accountId, $domain, $authCode, $privacy, $idempotencyKey, $requestHash, $client);
        } finally {
            $this->lock->release($lockName);
        }
    }

    /**
     * PV-270: the account's transfers of the last 90 days.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $accountId): array
    {
        $since = $this->clock->now()->modify('-' . self::LIST_DAYS . ' days');

        return array_map(static fn (TransferInView $view): array => $view->toArray(), $this->transfers->transfers($accountId, $since, self::LIST_LIMIT));
    }

    /**
     * @return array{order_id: string, order_number: string, invoice_number: string, replayed: bool}
     * @throws DomainTransferInRefused
     */
    private function placeLocked(string $identityId, string $accountId, string $domain, #[\SensitiveParameter] string $authCode, WhoisPrivacy $privacy, string $idempotencyKey, string $requestHash, ClientContext $client): array
    {
        $billing = $this->billing->find($accountId) ?? throw new DomainTransferInRefused(DomainTransferInRefused::BILLING_REQUIRED);
        if ($billing->details->postcode === null || $billing->details->postcode === '') {
            throw new DomainTransferInRefused(DomainTransferInRefused::POSTCODE_REQUIRED);
        }
        $quote = $this->transferQuote($domain);
        $reason = $this->reason($accountId, $domain, $quote);
        if ($reason !== null || $quote === null || $this->sealer === null) {
            throw new DomainTransferInRefused($reason ?? DomainTransferInRefused::UNAVAILABLE);
        }
        // PV-264, as checkout PV-102 to PV-104 and PV-112.
        if ($privacy === WhoisPrivacy::Private && !$quote->privacyOffered) {
            throw new DomainTransferInRefused(DomainTransferInRefused::PRIVACY_UNAVAILABLE);
        }
        if ($privacy === WhoisPrivacy::Public && $quote->privacyByRegistry) {
            throw new DomainTransferInRefused(DomainTransferInRefused::CHOICE_INVALID);
        }
        $now = $this->clock->now();
        $tax = $this->taxes->inForce($billing->details->country, $now);
        $price = $quote->price($billing->currency);
        $line = new NewOrderLine(
            $domain,
            $price,
            $tax->on(new Money($price, $billing->currency))->minorUnits,
            $quote->renew($billing->currency),
            $quote->registrar,
            $quote->transferCost->minor,
            $quote->transferCost->currency->value,
            $quote->rateSetId,
            $privacy,
            $privacy === WhoisPrivacy::Public ? $now : null,
            sealedAuthCode: $this->sealer->seal($domain, $authCode),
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
            // PV-287: every paid transfer in waits for a staff check before it starts (domain management G-6).
            true,
            $this->termsVersion,
            $idempotencyKey,
            $requestHash,
            $now,
            $now->modify('+' . Checkout::EXPIRES_AFTER_SECONDS . ' seconds'),
            [$line],
        );
        try {
            $numbers = $this->orders->place($order);
        } catch (DuplicateIdempotencyKey) {
            $previous = $this->orders->findByIdempotencyKey($accountId, $idempotencyKey) ?? throw new DomainTransferInRefused(DomainTransferInRefused::KEY_REUSED);

            return $this->replay($accountId, $previous, $requestHash);
        }
        // PV-271: amounts and the kind; never the name or the code.
        $this->audit->record(AuditEventType::ORDER_PLACED, AuditEvent::SUCCESS, $client, $identityId, $accountId, [
            'order' => $order->orderId,
            'lines' => 1,
            'total_minor' => $line->totalMinor(),
            'currency' => strtolower($billing->currency->value),
            'flagged' => true,
            'kind' => 'domain_transfer_in',
            'contact_consent' => true,
        ]);

        return ['order_id' => $order->orderId, 'order_number' => $numbers['order_number'], 'invoice_number' => $numbers['invoice_number'], 'replayed' => false];
    }

    /** The first reason the name cannot be transferred in now, or null (PV-259, PV-263, PV-268). */
    private function reason(string $accountId, string $domain, ?TransferQuote $quote): ?string
    {
        $holder = $this->transfers->holder($domain);

        return match (true) {
            $holder === $accountId => DomainTransferInRefused::ALREADY_WITH_US,
            // PV-259: another account's name looks like one we cannot take.
            $holder !== null, $quote === null, $this->sealer === null => DomainTransferInRefused::UNAVAILABLE,
            $this->transfers->openTransfer($domain) => DomainTransferInRefused::PENDING,
            default => null,
        };
    }

    private function transferQuote(string $domain): ?TransferQuote
    {
        return $this->transferable === [] ? null : $this->quotes->transferQuote(DomainNames::extension($domain), $this->transferable);
    }

    /** @throws DomainTransferInRefused */
    private static function name(string $name): string
    {
        $domain = strtolower(trim($name));
        if (strlen($domain) > 253 || !DomainNames::isValid($domain) || !str_contains($domain, '.')) {
            throw new DomainTransferInRefused(DomainTransferInRefused::INVALID);
        }

        return $domain;
    }

    /**
     * @param array{id: string, request_hash: string} $previous
     * @return array{order_id: string, order_number: string, invoice_number: string, replayed: bool}
     * @throws DomainTransferInRefused
     */
    private function replay(string $accountId, array $previous, string $requestHash): array
    {
        if (!hash_equals($previous['request_hash'], $requestHash)) {
            throw new DomainTransferInRefused(DomainTransferInRefused::KEY_REUSED);
        }
        $order = $this->orders->find($accountId, $previous['id']) ?? throw new DomainTransferInRefused(DomainTransferInRefused::KEY_REUSED);

        return ['order_id' => $order['id'], 'order_number' => $order['number'], 'invoice_number' => $order['invoice_number'], 'replayed' => true];
    }
}
