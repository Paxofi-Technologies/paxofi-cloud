<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Sync\DomainReader;
use PaxofiCloud\Application\Domains\Sync\DomainReading;

/** One registrar's answers about single domains, set by the test; found with a 2027 expiry unless told otherwise. */
final class ScriptedDomainReader implements DomainReader
{
    /** @var array<string, DomainReading|\Throwable> */
    public array $answers = [];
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

    public function readDomain(string $domain, \DateTimeImmutable $recordedExpiry): DomainReading
    {
        $this->calls[] = $domain;
        $answer = $this->answers[$domain] ?? DomainReading::found(new \DateTimeImmutable('2027-05-01T00:00:00Z'));
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer;
    }
}
