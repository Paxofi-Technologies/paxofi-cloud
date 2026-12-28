<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Providers;

use Paxofi\Core\Application;
use Paxofi\Core\Contracts\Configuration;
use Paxofi\Core\Contracts\Container;
use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\Provider;
use Paxofi\Core\Logging\StreamLogger;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Logging\RedactingLogger;

/** Puts RedactingLogger in front of PCF's log stream, for the web, the workers and the commands alike. */
final readonly class LoggingProvider implements Provider
{
    public function register(Application $application): void
    {
        $application->container()->singleton(Logger::class, static function (Container $c): Logger {
            $target = Resolve::get($c, Configuration::class)->get('observability.log.stream', 'php://stderr');
            $stream = is_string($target) ? fopen($target, 'ab') : false;
            if ($stream === false) {
                throw new \InvalidArgumentException('Unable to open the log stream.');
            }

            return new RedactingLogger(new StreamLogger($stream));
        });
    }

    public function boot(Application $application): void
    {
    }
}
