<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;
use PaxofiCloud\Application\Domains\Existing\RegistrarRenewalSetting;

/** Answers in order: true, false or a failure code; true once they run out. */
final class ScriptedRenewalSetting implements RegistrarRenewalSetting
{
    /** @var list<string> */
    public array $asked = [];
    /** @var list<bool|string> */
    public array $answers = [];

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

    public function turnOff(string $domain): bool
    {
        $this->asked[] = $domain;
        $answer = array_shift($this->answers) ?? true;
        if (is_string($answer)) {
            throw new RegistrarListFailed($answer);
        }

        return $answer;
    }
}
