<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\AutoRenew;

/** What one auto-renew run for a domain did (THREAT-MODEL-PROVISIONING.md PV-237 to PV-242); stored in `domain_auto_renew_runs.outcome`. */
final class AutoRenewOutcome
{
    /** The run row is claimed and nothing is finished yet. */
    public const string STARTED = 'started';
    /** PV-240: the renewal order was placed and paid from credit. */
    public const string RENEWED = 'renewed';
    /** PV-239, PV-241: the available credit does not cover the whole total. */
    public const string INSUFFICIENT_CREDIT = 'insufficient_credit';
    /** PV-238: the identity that turned auto-renew on may no longer make payments. */
    public const string CONSENT_LAPSED = 'consent_lapsed';
    /** Renewal is not offered for this term at the moment (window, registrar, an open order, the term limit). */
    public const string NOT_RENEWABLE = 'not_renewable';
    /** Something unexpected; logged by class, tried again the next day. */
    public const string FAILED = 'failed';

    public const array ALL = [self::STARTED, self::RENEWED, self::INSUFFICIENT_CREDIT, self::CONSENT_LAPSED, self::NOT_RENEWABLE, self::FAILED];

    private function __construct()
    {
    }
}
