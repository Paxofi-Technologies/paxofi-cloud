<?php

declare(strict_types=1);

namespace PaxofiCloud\Cli;

use Paxofi\Core\Contracts\Command;
use PaxofiCloud\Application\Email\EmailRetention;

/**
 * `bin/paxoficloud mail:purge` — runs the outbox retention now (email threat
 * model E-16): deletes sent and dead-lettered rows older than the fixed
 * periods, with their delivery reports. Unsent mail is never deleted. Prints
 * counts only. Run it again if it reports "complete=no".
 */
final readonly class MailPurgeCommand implements Command
{
    /** @param \Closure(): EmailRetention $retention */
    public function __construct(private \Closure $retention, private Console $console)
    {
    }

    public function name(): string
    {
        return 'mail:purge';
    }

    public function execute(array $arguments): int
    {
        if ($arguments !== []) {
            $this->console->error(sprintf('mail:purge takes no arguments; retention is fixed at %d days for sent and %d days for dead-lettered email.', EmailRetention::SENT_DAYS, EmailRetention::DEAD_DAYS));

            return 1;
        }
        $run = ($this->retention)()->run();
        $this->console->line(sprintf(
            'email retention sent=%d dead=%d events=%d complete=%s',
            $run->sent,
            $run->dead,
            $run->events,
            $run->complete ? 'yes' : 'no',
        ));

        return $run->failed ? 1 : 0;
    }
}
