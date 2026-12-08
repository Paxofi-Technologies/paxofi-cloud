<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Registrar\ApiProbeResult;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;

/** A registrar's fixed read-only API calls, made to learn its response formats (GO-10). */
interface RegistrarApiProbe
{
    public function provider(): string;

    /** @return list<string> the operation names, in the order they are called */
    public function operations(): array;

    /** @throws RegistrarUnavailable credential_missing or credential_invalid: nothing can be called */
    public function probe(string $operation): ApiProbeResult;
}
