<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** Why a change on the Existing domains page was refused: a fixed code. */
final class ExistingDomainRefused extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string NOT_FOUND = 'not_found';
    public const string THROTTLED = 'too_many_attempts';
    public const string STEP_UP = 'step_up_failed';
    /** ED-22: it is already with a customer here. */
    public const string ALREADY_HERE = 'already_here';
    /** A proposal for this domain is waiting already. */
    public const string PENDING = 'proposal_pending';
    /** The account has no active owner with a confirmed email. */
    public const string CUSTOMER_NOT_READY = 'customer_not_ready';
    /** Hidden, gone from the registrar, or not where the action needs it. */
    public const string UNAVAILABLE = 'domain_unavailable';
    /** E-05: the member who proposed it cannot approve it. */
    public const string SAME_STAFF = 'same_staff';
    /** ED-18: an order or a change for the domain is open, or it is on abuse hold. */
    public const string BUSY = 'domain_busy';

    /** ED-9: the address is on the shared list already. */
    public const string ALREADY_SHARED = 'already_shared';

    /** @param self::* $reason */
    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Existing domains: ' . $reason);
    }
}
