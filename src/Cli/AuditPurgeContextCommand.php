<?php

declare(strict_types=1);

namespace PaxofiCloud\Cli;

use Paxofi\Core\Contracts\Command;
use PaxofiCloud\Application\Audit\AuditContextRetention;

/**
 * `bin/paxoficloud audit:purge-context` — deletes request context (IP,
 * location, user agent) older than 180 days (threat model T-51, §6.14). The
 * events and the chain stay intact. The mail worker runs the same code every
 * day; this is for catching up by hand. One run is bounded: on
 * `complete=no`, run it again.
 */
final readonly class AuditPurgeContextCommand implements Command
{
    /** @param \Closure(): AuditContextRetention $retention built only when it runs */
    public function __construct(private \Closure $retention, private Console $console)
    {
    }

    public function name(): string
    {
        return 'audit:purge-context';
    }

    public function execute(array $arguments): int
    {
        if ($arguments !== []) {
            $this->console->error('audit:purge-context takes no arguments; retention is fixed at ' . AuditContextRetention::RETENTION_DAYS . ' days.');

            return 1;
        }
        $run = ($this->retention)()->run();
        $this->console->line(sprintf('audit context purged rows=%d complete=%s', $run->rows, $run->complete ? 'yes' : 'no'));
        if ($run->failed) {
            $this->console->error('Audit context purge stopped early; see the audit.context_retention_failed log line.');

            return 1;
        }

        return 0;
    }
}
