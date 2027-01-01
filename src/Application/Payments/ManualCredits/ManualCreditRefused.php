<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Payments\ManualCredits;

/** Why a manual bank credit or its reversal could not be recorded or decided (THREAT-MODEL-PAYMENTS.md §22); the reason is a fixed code. */
final class ManualCreditRefused extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';
    /** MC-9: the switch is off. */
    public const string OFF = 'manual_credit_off';
    public const string NOT_FOUND = 'not_found';
    /** MC-1: the account's billing currency is not naira, or it has no billing details. */
    public const string NOT_NAIRA = 'manual_credit_currency';
    /** MC-5: the bank reference is already on a credit that waits or was added. */
    public const string REFERENCE_USED = 'bank_reference_used';
    /** MC-12: too many credits wait for approval. */
    public const string TOO_MANY_WAITING = 'too_many_waiting';
    /** MC-2, MC-7: the member who asked may not decide. */
    public const string OWN_REQUEST = 'own_request';
    /** MC-8: only the member who asked may cancel. */
    public const string NOT_YOURS = 'not_yours';
    /** MC-8: the credit is not at the stage the decision names. */
    public const string WRONG_STAGE = 'wrong_stage';
    /** MC-7: the customer no longer has the whole amount as unspent credit. */
    public const string NOT_ENOUGH_CREDIT = 'not_enough_credit';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Manual credit refused: ' . $reason);
    }
}
