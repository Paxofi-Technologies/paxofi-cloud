<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

use PaxofiCloud\Application\Domains\Sync\DomainReading;

/** A list or owner read that did not work: one of DomainReading's fixed codes, or an incomplete list (ED-4). Never the registrar's text. */
final class RegistrarListFailed extends \RuntimeException
{
    public const string INCOMPLETE = 'list_incomplete';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('Registrar list failed: ' . $reason);
    }

    /** A credential problem or a rate limit: nothing more is asked of that registrar for now. */
    public function stopsRegistrar(): bool
    {
        return in_array($this->reason, [DomainReading::CREDENTIAL_MISSING, DomainReading::UNAUTHORISED, DomainReading::RATE_LIMITED], true);
    }

    /** The code for an HTTP status that is not a success, or null. */
    public static function ofStatus(int $status): ?self
    {
        return match (true) {
            in_array($status, [301, 302, 401, 403], true) => new self(DomainReading::UNAUTHORISED),
            $status === 429 => new self(DomainReading::RATE_LIMITED),
            $status < 200 || $status > 299 => new self(DomainReading::REGISTRAR_ERROR),
            default => null,
        };
    }
}
