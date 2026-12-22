<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Cleanup;

use PaxofiCloud\Application\Domains\Dns\OurNameServers;

/** What the registry says about a domain's name servers (PV-349). */
final readonly class RegistryDelegation
{
    public const string NOT_REGISTERED = 'not_registered';
    public const string DELEGATED = 'delegated';
    public const string UNKNOWN = 'unknown';

    /** @param list<string> $hosts lower-case host names without the final dot; only for DELEGATED */
    private function __construct(public string $kind, public array $hosts = [])
    {
    }

    public static function notRegistered(): self
    {
        return new self(self::NOT_REGISTERED);
    }

    /** @param list<string> $hosts */
    public static function delegated(array $hosts): self
    {
        return new self(self::DELEGATED, $hosts);
    }

    public static function unknown(): self
    {
        return new self(self::UNKNOWN);
    }

    /** True while the registry still sends the domain to one of our name servers. */
    public function usesOurNameServers(): bool
    {
        return $this->kind === self::DELEGATED && OurNameServers::anyIn($this->hosts);
    }
}
