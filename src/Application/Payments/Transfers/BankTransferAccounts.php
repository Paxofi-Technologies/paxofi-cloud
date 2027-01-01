<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\Transfers;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\BankTransferStore;
use PaxofiCloud\Application\Contracts\BillingStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Domain\Identity\CustomerPermission;
use PaxofiCloud\Domain\Money\Currency;

/**
 * "Pay by bank transfer" for customers (THREAT-MODEL-PAYMENTS.md BT-1, BT-2,
 * BT-4, BT-13). The web tier only records the request; the payments worker
 * asks Paystack (TransferAccountIssuer). The account and the member always
 * come from the session.
 */
final readonly class BankTransferAccounts
{
    /** PT-111: at most this many requests an hour per account. */
    public const int REQUESTS_PER_HOUR = 5;

    public function __construct(
        private BankTransferStore $transfers,
        private BillingStore $billing,
        private SwitchReader $switches,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
    }

    /**
     * What the "Pay by bank transfer" panel shows. An account number already
     * given out is shown whether or not the switch is on (BT-13).
     *
     * @return array{enabled: bool, state: 'none'|'requested'|'active'|'failed', account_number: ?string, account_name: ?string, bank_name: ?string, currency_ok: bool}
     * @throws PaymentRefused
     */
    public function show(string $identityId, string $accountId): array
    {
        $this->authorise($identityId, $accountId);
        $row = $this->transfers->account($accountId);
        $active = $row !== null && $row['state'] === 'active';

        return [
            'enabled' => $this->switches->isOn(OperatingSwitch::BankTransferAccounts),
            'state' => $row === null ? 'none' : $row['state'],
            'account_number' => $active ? $row['account_number'] : null,
            'account_name' => $active ? $row['account_name'] : null,
            'bank_name' => $active ? $row['bank_name'] : null,
            'currency_ok' => $this->billing->find($accountId)?->currency === Currency::NGN,
        ];
    }

    /** @throws PaymentRefused */
    public function request(string $identityId, string $accountId, ClientContext $client): void
    {
        $this->authorise($identityId, $accountId);
        if (!$this->switches->isOn(OperatingSwitch::BankTransferAccounts)) {
            throw new PaymentRefused(PaymentRefused::TRANSFER_ACCOUNTS_OFF);
        }
        $billing = $this->billing->find($accountId) ?? throw new PaymentRefused(PaymentRefused::BILLING_DETAILS);
        if ($billing->currency !== Currency::NGN) {
            throw new PaymentRefused(PaymentRefused::TRANSFER_CURRENCY);
        }
        $retry = $this->limiter->hit('payments:transfer_account:' . $accountId, self::REQUESTS_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new PaymentRefused(PaymentRefused::TOO_MANY, $retry);
        }
        $id = bin2hex(random_bytes(16));
        if (!$this->transfers->request($id, $accountId, $identityId, $this->clock->now())) {
            throw new PaymentRefused(PaymentRefused::TRANSFER_ACCOUNT_EXISTS);
        }
        $this->audit->record(AuditEventType::PAYMENT_TRANSFER_ACCOUNT_REQUESTED, AuditEvent::SUCCESS, $client, $identityId, $accountId, ['gateway' => 'paystack']);
    }

    /** @throws PaymentRefused */
    private function authorise(string $identityId, string $accountId): void
    {
        if (!$this->billing->may($identityId, $accountId, CustomerPermission::PaymentsMake)) {
            throw new PaymentRefused(PaymentRefused::NOT_OWNER);
        }
    }
}
