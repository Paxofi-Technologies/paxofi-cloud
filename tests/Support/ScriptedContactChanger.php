<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Contacts\DomainContactChanger;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/** A registrar's contact call that answers from a script and records what it was asked. */
final class ScriptedContactChanger implements DomainContactChanger
{
    /** @var list<array{string, Registrant}> */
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

    public function changeContacts(string $domain, Registrant $registrant): JobOutcome
    {
        $this->calls[] = [$domain, $registrant];
        $next = array_shift($this->script) ?? JobOutcome::retry('provider_error');
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }
}
