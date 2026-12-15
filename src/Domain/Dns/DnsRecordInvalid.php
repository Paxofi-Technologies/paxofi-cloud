<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Dns;

/** A record that does not pass DM-14. Carries a fixed code per field, never the value that was sent. */
final class DnsRecordInvalid extends \DomainException
{
    public const string REQUIRED = 'required';
    public const string INVALID = 'invalid';
    public const string TOO_LONG = 'too_long';
    public const string OUT_OF_RANGE = 'out_of_range';
    public const string NOT_ALLOWED = 'not_allowed';
    public const string OUTSIDE_ZONE = 'outside_zone';
    public const string APEX = 'not_at_apex';

    /** @param array<string, string> $errors field => code */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('DNS record refused.');
    }
}
