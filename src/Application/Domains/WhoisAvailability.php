<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\WhoisLookup;

/**
 * Availability of one name from port-43 WHOIS (DS-15 to DS-17, DS-19), run
 * only in the provider worker. The server comes from WhoisServerDirectory;
 * each server is asked at most 4 times a second and 30 times a minute across
 * all users, and over that the answer is unknown with no call. Any failure
 * is unknown, never available. Names and replies are never logged.
 */
final readonly class WhoisAvailability
{
    public const int SERVER_PER_SECOND = 4;
    public const int SERVER_PER_MINUTE = 30;

    public function __construct(
        private WhoisLookup $whois,
        private WhoisServerDirectory $servers,
        private RateLimiter $limiter,
        private ?PrivateExtensions $private = null,
    ) {
    }

    /** @return 'available'|'taken'|'unknown' */
    public function check(string $domain, ?string $fixedServer = null, ?string $extraPhrase = null): string
    {
        $status = $this->lookup($domain, $fixedServer, $extraPhrase)->status;

        return match ($status) {
            'available' => 'available',
            'taken' => 'taken',
            default => 'unknown',
        };
    }

    /**
     * The same check with the server, a reason code and the time (DS-28,
     * DS-29). Only the staff test asks for the reply ($keepReply); it is
     * never logged or stored here.
     */
    public function lookup(string $domain, ?string $fixedServer = null, ?string $extraPhrase = null, bool $keepReply = false): LookupOutcome
    {
        $start = hrtime(true);
        $tld = explode('.', $domain, 2)[1] ?? '';
        if ($tld === '') {
            return new LookupOutcome('whois', 'not_used', reason: 'whois.no_server');
        }
        $server = $this->servers->serverFor($tld, $fixedServer);
        if ($server === null) {
            return new LookupOutcome('whois', 'not_used', reason: 'whois.no_server');
        }
        if (($fixedServer === null || !WhoisReplyReader::isValidServer($fixedServer)) && $this->private?->isPrivate($tld) === true) {
            // DS-33: the parent's WHOIS knows only the extension itself. A server staff set for it is still used.
            return new LookupOutcome('whois', 'not_used', $server, 'whois.private_extension');
        }
        $key = hash('sha256', $server);
        if ($this->limiter->hit('whois:server:1:' . $key, self::SERVER_PER_SECOND, 1) > 0
            || $this->limiter->hit('whois:server:60:' . $key, self::SERVER_PER_MINUTE, 60) > 0) {
            return new LookupOutcome('whois', 'unknown', $server, 'whois.rate_limited');
        }
        try {
            $reply = $this->whois->query($server, $domain);
        } catch (WhoisUnavailable $e) {
            return new LookupOutcome('whois', 'unknown', $server, $e->reason, LookupOutcome::since($start));
        }
        $status = WhoisReplyReader::read($reply, $extraPhrase);

        return new LookupOutcome(
            'whois',
            $status,
            $server,
            $status === 'unknown' ? 'whois.refused' : null,
            LookupOutcome::since($start),
            $keepReply ? self::printable($reply) : null,
        );
    }

    /** The reply as plain text: tab, newline and printable characters only, at most 32 KiB (DS-28, DS-T26). */
    public static function printable(string $reply): string
    {
        $reply = str_replace("\r\n", "\n", $reply);
        if (!mb_check_encoding($reply, 'UTF-8')) {
            // Many ccTLD registries still answer in Latin-1.
            $reply = mb_convert_encoding($reply, 'UTF-8', 'ISO-8859-1');
        }
        // Control and format characters (bidi overrides, zero-width) go; tab and newline stay.
        $reply = (string) preg_replace('/[^\P{C}\t\n]/u', '', $reply);

        return mb_strcut($reply, 0, 32 * 1024, 'UTF-8');
    }
}
