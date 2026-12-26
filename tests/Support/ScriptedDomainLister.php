<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Existing\RegistrarDomain;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainList;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainLister;
use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;

/** A registrar's list set by the test; a code in place of a list or an email fails that read. */
final class ScriptedDomainLister implements RegistrarDomainLister
{
    /** @var array<string, ?string>|string name => owner email, or a failure code */
    public array|string $domains = [];
    /** @var array<string, string> name => failure code of the owner read */
    public array $ownerFailures = [];
    /** Given as it is instead of $domains. */
    public ?RegistrarDomainList $list = null;
    /** @var list<string> */
    public array $calls = [];

    public function __construct(private readonly string $provider, private readonly bool $simulated = true)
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

    public function listDomains(): RegistrarDomainList
    {
        $this->calls[] = 'list';
        if ($this->list !== null) {
            return $this->list;
        }
        if (is_string($this->domains)) {
            throw new RegistrarListFailed($this->domains);
        }
        $expires = new \DateTimeImmutable('2027-05-01T00:00:00Z');

        return new RegistrarDomainList(array_map(static fn (string $name): RegistrarDomain => new RegistrarDomain($name, true, null, $expires), array_keys($this->domains)));
    }

    public function ownerEmail(string $domain): ?string
    {
        $this->calls[] = $domain;
        if (isset($this->ownerFailures[$domain])) {
            throw new RegistrarListFailed($this->ownerFailures[$domain]);
        }

        return is_array($this->domains) ? $this->domains[$domain] ?? null : null;
    }
}
