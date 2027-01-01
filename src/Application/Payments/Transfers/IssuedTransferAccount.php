<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\Transfers;

/**
 * The receiving account Paystack gave us for one PaxofiCloud account
 * (THREAT-MODEL-PAYMENTS.md BT-4). All of it is ours to show the customer;
 * none of it is the customer's own bank details.
 */
final readonly class IssuedTransferAccount
{
    public const string CUSTOMER_CODE = '/^CUS_[a-z0-9]{6,28}$/D';
    public const string ACCOUNT_NUMBER = '/^[0-9]{10}$/D';
    public const string GATEWAY_ID = '/^[1-9][0-9]{0,19}$/D';

    public function __construct(
        public string $customerCode,
        public string $gatewayAccountId,
        public string $accountNumber,
        public string $accountName,
        public string $bankName,
    ) {
        if (preg_match(self::CUSTOMER_CODE, $customerCode) !== 1 || preg_match(self::GATEWAY_ID, $gatewayAccountId) !== 1
            || preg_match(self::ACCOUNT_NUMBER, $accountNumber) !== 1) {
            throw new \InvalidArgumentException('Not a transfer account.');
        }
        if (self::text($accountName, 120) === null || self::text($bankName, 80) === null) {
            throw new \InvalidArgumentException('Not a transfer account.');
        }
    }

    /** Visible text only, at most $max characters (shown in the customer's browser as React text). */
    public static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value !== '' && mb_strlen($value) <= $max && preg_match('/^[^\p{C}]+$/u', $value) === 1 ? $value : null;
    }
}
