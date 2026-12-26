<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** Why a plan, or whether it renews, was not changed: a fixed code (THREAT-MODEL-HOSTING.md HO-41, HO-56). */
final class PlanChangeRefused extends \RuntimeException
{
    public const string MALFORMED = 'malformed_request';
    public const string NOT_FOUND = 'service_not_found';
    public const string NOT_ALLOWED = 'not_permitted';
    public const string UNAVAILABLE = 'plan_change_unavailable';
    public const string TERM_ENDING = 'term_ending';
    /** HO-48: the next term is paid and has not started. */
    public const string RENEWED = 'renewal_paid';
    public const string RENEWAL_PAYING = 'renewal_payment_pending';
    public const string PENDING = 'plan_change_pending';
    public const string NOT_READY = 'plan_change_not_ready';
    public const string PRICE_CHANGED = 'price_changed';
    public const string TERMS_REQUIRED = 'terms_not_accepted';
    public const string BUSY = 'plan_change_busy';
    /** HO-56: the paid period is over, so there is nothing left to choose. */
    public const string PERIOD_OVER = 'period_over';
    /** HO-46: paying from credit needs renewal to be on. */
    public const string RENEWAL_OFF = 'renewal_off';
    public const string TOO_MANY = 'too_many_requests';

    /** @param self::* $reason */
    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Plan not changed: ' . $reason);
    }
}
