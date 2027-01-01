<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

/** Why a customer could not start a payment or cancel an order; the reason is a fixed code the portal maps to text. */
final class PaymentRefused extends \RuntimeException
{
    public const string KEY_INVALID = 'idempotency_key_invalid';
    public const string KEY_REUSED = 'idempotency_key_reused';
    public const string NOT_OWNER = 'not_account_owner';
    public const string INVOICE_NOT_FOUND = 'invoice_not_found';
    public const string NOT_PAYABLE = 'invoice_not_payable';
    public const string EXPIRED = 'invoice_expired';
    public const string GATEWAY_UNAVAILABLE = 'gateway_unavailable';
    public const string BELOW_MINIMUM = 'below_gateway_minimum';
    public const string TOO_MANY_OPEN = 'too_many_open_attempts';
    public const string TOO_MANY = 'too_many_attempts';
    public const string ATTEMPT_NOT_FOUND = 'payment_not_found';
    public const string ORDER_NOT_FOUND = 'order_not_found';
    public const string NOT_CANCELLABLE = 'order_not_cancellable';
    public const string PAYMENT_IN_PROGRESS = 'payment_in_progress';
    // Paying from account credit (TF-9).
    public const string CREDIT_NOT_ENOUGH = 'credit_not_enough';
    // Staff have put the account's credit on hold (TF-11): neither spent nor topped up.
    public const string CREDIT_ON_HOLD = 'credit_on_hold';
    // Topping up account credit (TF-2, TF-3, TF-12).
    public const string TOP_UP_OFF = 'top_up_off';
    public const string TOP_UP_AMOUNT = 'top_up_amount';
    public const string CREDIT_LIMIT = 'credit_limit';
    public const string BILLING_DETAILS = 'billing_details_required';
    public const string EMAIL_UNCONFIRMED = 'email_unconfirmed';
    // Bank transfer accounts (BT-1, BT-13).
    public const string TRANSFER_ACCOUNTS_OFF = 'transfer_accounts_off';
    public const string TRANSFER_CURRENCY = 'transfer_currency';
    public const string TRANSFER_ACCOUNT_EXISTS = 'transfer_account_exists';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct($reason);
    }
}
