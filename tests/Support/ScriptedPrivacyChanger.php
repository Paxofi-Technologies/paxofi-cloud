<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyChanger;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/** A registrar's privacy call that answers from a script and records what it was asked. */
final class ScriptedPrivacyChanger implements DomainPrivacyChanger
{
    /** @var list<array{string, WhoisPrivacy}> */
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

    public function changePrivacy(string $domain, WhoisPrivacy $privacy, ?string $contactEmail = null): JobOutcome
    {
        $this->calls[] = [$domain, $privacy];
        $next = array_shift($this->script) ?? JobOutcome::retry('provider_error');
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }
}
