<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use Paxofi\Core\Contracts\Repository;

/**
 * Runs another writer's whole transaction, once, just before the first query
 * that contains the given text: the moment a transaction would have waited
 * for a lock that the other writer held. It makes a race happen every time.
 */
final class InterleavingRepository implements Repository
{
    public bool $ran = false;

    /** @param \Closure(): void $other */
    public function __construct(private readonly Repository $inner, private readonly string $before, private readonly \Closure $other)
    {
    }

    public function fetchAll(string $sql, array $parameters = []): array
    {
        if (!$this->ran && str_contains($sql, $this->before)) {
            $this->ran = true;
            ($this->other)();
        }

        return $this->inner->fetchAll($sql, $parameters);
    }
}
