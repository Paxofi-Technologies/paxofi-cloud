<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** An account as the server describes it (THREAT-MODEL-HOSTING.md HO-14). */
final readonly class FoundHostingAccount
{
    public function __construct(
        public string $domain,
        public string $package,
        /** Why it is suspended, in the server's words; null when it is not suspended. */
        public ?string $suspendReason = null,
    ) {
    }
}
