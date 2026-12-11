<?php

declare(strict_types=1);

namespace PaxofiCloud\Cli;

use Paxofi\Core\Contracts\Command;
use PaxofiCloud\Application\Email\EmailRetention;
use PaxofiCloud\Infrastructure\Email\EmailWorker;

/**
 * `bin/paxoficloud mail:work [--once] [--max-seconds=N]` — sends queued email.
 * Runs for a bounded time (default one hour) and exits so the container
 * restarts it with fresh memory and configuration. Once per process, during
 * the daily retention hour, it also deletes old finished rows (email threat
 * model E-16); a retention failure is reported and sending carries on.
 */
final readonly class MailWorkCommand implements Command
{
    /**
     * @param \Closure(): EmailWorker $worker built lazily so secrets are read only when it runs
     * @param (\Closure(int): void)|null $sleep
     * @param (\Closure(): EmailRetention)|null $retention the daily clean-up (E-16), also built lazily
     */
    public function __construct(private \Closure $worker, private Console $console, private ?\Closure $sleep = null, private ?\Closure $retention = null)
    {
    }

    public function name(): string
    {
        return 'mail:work';
    }

    public function execute(array $arguments): int
    {
        $once = in_array('--once', $arguments, true);
        $maxSeconds = 3600;
        foreach ($arguments as $argument) {
            if (preg_match('/^--max-seconds=(\d{1,6})$/', (string) $argument, $m) === 1) {
                $maxSeconds = max(1, (int) $m[1]);
            }
        }

        try {
            $worker = ($this->worker)();
        } catch (\InvalidArgumentException $e) {
            $this->console->error('Mail worker is not configured: ' . $e->getMessage());

            return 1;
        }

        $sleep = $this->sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $deadline = time() + $maxSeconds;
        $retention = null;
        $retentionDone = $once || $this->retention === null;
        do {
            $processed = $worker->runOnce();
            if (!$retentionDone && $this->retention !== null) {
                try {
                    $retention ??= ($this->retention)();
                    if ($retention->isDue()) {
                        $retentionDone = true;
                        $this->retain($retention);
                    }
                } catch (\Throwable $e) {
                    // Mail keeps flowing; the next process tries again (M-27).
                    $retentionDone = true;
                    $this->console->error('Email retention failed: ' . $e::class);
                }
            }
            if ($once) {
                $this->console->line(sprintf('Processed %d email(s).', $processed));

                return 0;
            }
            if ($processed === 0) {
                $sleep(2);
            }
        } while (time() < $deadline);

        return 0;
    }

    private function retain(EmailRetention $retention): void
    {
        $run = $retention->run();
        if ($run->failed) {
            $this->console->error('Email retention stopped early; see the email.retention_failed log line.');
        }
    }
}
