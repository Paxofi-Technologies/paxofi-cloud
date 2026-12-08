<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\ApiCheckStore;
use PaxofiCloud\Application\Registrar\ApiCheckRun;

final class InMemoryApiCheckStore implements ApiCheckStore
{
    /** @var list<ApiCheckRun> */
    public array $runs = [];

    public function save(ApiCheckRun $run): void
    {
        $this->runs[] = $run;
    }

    public function latest(string $provider): ?ApiCheckRun
    {
        $mine = array_values(array_filter($this->runs, static fn (ApiCheckRun $r): bool => $r->provider === $provider));

        return $mine === [] ? null : $mine[count($mine) - 1];
    }
}
