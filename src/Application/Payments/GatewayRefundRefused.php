<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments;

/**
 * The gateway answered a refund request with a definite no: no refund was
 * created, so the refund is failed rather than left to be looked up (PY-27).
 *
 * The reason is one of a fixed set of codes, read from the gateway's answer
 * by GatewayResponses::refundRefusal(); the gateway's own words are never
 * kept or logged (PY-19, PT-54). `gateway_refused` means the answer did not
 * match any known cause.
 */
final class GatewayRefundRefused extends \RuntimeException
{
    public const string UNRECOGNISED = 'gateway_refused';

    /** The failure reasons a refusal can carry; each fits refunds.failure_reason. */
    public const array REASONS = [
        self::UNRECOGNISED,
        'refused_already_refunded',
        'refused_low_balance',
        'refused_not_settled',
        'refused_currency',
        'refused_amount',
        'refused_unknown_payment',
        'refused_not_allowed',
    ];

    public readonly string $reason;

    public function __construct(string $reason = self::UNRECOGNISED, public readonly ?int $httpStatus = null)
    {
        $this->reason = in_array($reason, self::REASONS, true) ? $reason : self::UNRECOGNISED;
        parent::__construct('The gateway refused the refund.');
    }
}
