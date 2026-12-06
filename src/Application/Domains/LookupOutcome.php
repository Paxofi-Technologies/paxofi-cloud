<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

/**
 * What one source said about one name (THREAT-MODEL-DOMAIN-SEARCH.md DS-28,
 * DS-29): the answer, a fixed reason code when it was not conclusive, the
 * server host asked and the time taken. Only the staff "Test a lookup" tool
 * keeps the WHOIS reply, and only for the person who asked; health counts
 * keep the source, host and code, never the name.
 */
final readonly class LookupOutcome
{
    public const array SOURCES = ['dns', 'registrar', 'rdap', 'whois'];
    /** `unavailable`: the registrar will not sell it (reserved or blocked). */
    public const array STATUSES = ['available', 'taken', 'unavailable', 'unknown', 'not_used'];

    /** Codes that mean the server could not be reached, as opposed to an unclear answer. */
    public const array FAILURES = [
        'rdap.no_answer',
        WhoisUnavailable::NOT_RESOLVED,
        WhoisUnavailable::NOT_PUBLIC,
        WhoisUnavailable::CONNECT_FAILED,
        WhoisUnavailable::TIMEOUT,
        WhoisUnavailable::EMPTY,
        'registrar.unauthorised',
        'registrar.provider_error',
        'registrar.malformed',
        'registrar.transport',
        'registrar.credential_missing',
        'registrar.credential_invalid',
    ];

    /**
     * @param 'dns'|'registrar'|'rdap'|'whois' $source
     * @param 'available'|'taken'|'unavailable'|'unknown'|'not_used' $status `not_used`: the source has no server or is not set up for this extension
     */
    public function __construct(
        public string $source,
        public string $status,
        public ?string $server = null,
        public ?string $reason = null,
        public int $milliseconds = 0,
        public ?string $reply = null,
    ) {
        if ($reason !== null && preg_match('/^[a-z0-9_.]{1,48}$/', $reason) !== 1) {
            throw new \InvalidArgumentException('A reason must be a fixed code.');
        }
        if ($server !== null && !WhoisReplyReader::isValidServer($server)) {
            throw new \InvalidArgumentException('A server must be a host name.');
        }
    }

    public function conclusive(): bool
    {
        return in_array($this->status, ['available', 'taken', 'unavailable'], true);
    }

    /** answered, unknown or failed, for the health counts (DS-29); null when the source was not used. */
    public function bucket(): ?string
    {
        return match (true) {
            $this->status === 'not_used' => null,
            $this->conclusive() => 'answered',
            $this->reason !== null && in_array($this->reason, self::FAILURES, true) => 'failed',
            default => 'unknown',
        };
    }

    /** The same outcome without the reply, for anything that is kept. */
    public function withoutReply(): self
    {
        return new self($this->source, $this->status, $this->server, $this->reason, $this->milliseconds);
    }

    /** The host of an https URL, or null. */
    public static function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && WhoisReplyReader::isValidServer(strtolower($host)) ? strtolower($host) : null;
    }

    /** Milliseconds since an hrtime(true) start. */
    public static function since(int|float $start): int
    {
        return (int) max(0, round((hrtime(true) - $start) / 1_000_000));
    }
}
