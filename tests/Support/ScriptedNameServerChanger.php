<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\NameServers\DomainNameServerChanger;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/** A registrar's name server call that answers from a script and records what it was asked. */
final class ScriptedNameServerChanger implements DomainNameServerChanger
{
    /** @var list<array{string, list<string>}> */
    public array $calls = [];

    /** @param list<JobOutcome|\Throwable> $script */
    public function __construct(private string $provider, private bool $simulated, private array $script)
    {
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function simulated(): bool
    {
        return $this->simulated;
    }

    public function changeNameServers(string $domain, array $hosts): JobOutcome
    {
        $this->calls[] = [$domain, $hosts];
        $next = array_shift($this->script) ?? JobOutcome::retry('provider_error');
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }
}
