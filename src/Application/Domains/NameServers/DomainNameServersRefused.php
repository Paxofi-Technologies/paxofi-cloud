<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

/** Why a name server change request was refused (THREAT-MODEL-PROVISIONING.md PV-165 to PV-169). A fixed code. */
final class DomainNameServersRefused extends \RuntimeException
{
    public const string INVALID = 'validation_failed';
    public const string MALFORMED = 'malformed_request';
    public const string NEEDS_GLUE = 'nameserver_needs_glue';
    public const string NOT_FOUND = NameServerRequestResult::NOT_FOUND;
    public const string UNAVAILABLE = NameServerRequestResult::UNAVAILABLE;
    public const string PENDING = NameServerRequestResult::PENDING;
    public const string UNCHANGED = NameServerRequestResult::UNCHANGED;
    public const string TOO_MANY = NameServerRequestResult::TOO_MANY;
    public const string SUSPENDED = NameServerRequestResult::SUSPENDED;

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Name server change refused: ' . $reason);
    }
}
