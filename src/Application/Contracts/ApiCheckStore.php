<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Registrar\ApiCheckRun;

/** Registrar API checks (migration 0033, GO-10). Written once, never edited. */
interface ApiCheckStore
{
    public function save(ApiCheckRun $run): void;

    /** The newest check for this provider, with its calls in order; null if none has run. */
    public function latest(string $provider): ?ApiCheckRun;
}
