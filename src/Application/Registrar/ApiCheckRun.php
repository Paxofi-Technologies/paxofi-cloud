<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Registrar;

/** One finished registrar API check (GO-10): its calls, or a fixed failure reason when none could be made. */
final readonly class ApiCheckRun
{
    /** @param list<ApiProbeResult> $items */
    public function __construct(
        public string $id,
        public string $provider,
        public string $trigger,
        public \DateTimeImmutable $checkedAt,
        public ?string $failure,
        public array $items,
    ) {
        if (preg_match('/^[0-9a-f]{32}$/', $id) !== 1 || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $provider) !== 1 || !in_array($trigger, ['manual', 'cli'], true)
            || ($failure !== null && !in_array($failure, RegistrarUnavailable::REASONS, true)) || ($failure !== null && $items !== [])) {
            throw new \InvalidArgumentException('Invalid API check run.');
        }
    }

    public function ok(): int
    {
        return count(array_filter($this->items, static fn (ApiProbeResult $i): bool => $i->outcome === 'ok'));
    }
}
