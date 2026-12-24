<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/** A breaker that is open for the providers given and records what each call reported. */
final class RecordingCircuit implements ProviderCircuit
{
    /** @var list<array{string, ?string, ?string}> provider, result, code */
    public array $records = [];

    /** @param array<string, int> $open provider => seconds to wait */
    public function __construct(private readonly array $open = [])
    {
    }

    public function wait(string $provider): int
    {
        return $this->open[$provider] ?? 0;
    }

    public function state(string $provider): CircuitState
    {
        return $this->wait($provider) > 0 ? CircuitState::Open : CircuitState::Closed;
    }

    public function record(string $provider, ?JobOutcome $outcome): void
    {
        $this->records[] = [$provider, $outcome?->result, $outcome?->code];
    }
}
