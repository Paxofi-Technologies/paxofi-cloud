<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Sync;

use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * What a registrar says about one domain in our account
 * (THREAT-MODEL-PROVISIONING.md PV-302): found with its expiry, not at the
 * registrar, or unknown with a fixed code. Only a reply that names the
 * domain and carries a readable expiry is `found`.
 */
final readonly class DomainReading
{
    public const string FOUND = 'found';
    public const string NOT_AT_REGISTRAR = 'not_at_registrar';
    public const string UNKNOWN = 'unknown';

    public const string CREDENTIAL_MISSING = 'credential_missing';
    public const string UNAUTHORISED = 'registrar_unauthorised';
    public const string RATE_LIMITED = 'rate_limited';
    public const string REGISTRAR_ERROR = 'registrar_error';
    private const array CODES = [self::CREDENTIAL_MISSING, self::UNAUTHORISED, self::RATE_LIMITED, self::REGISTRAR_ERROR];

    /** @param self::FOUND|self::NOT_AT_REGISTRAR|self::UNKNOWN $outcome */
    private function __construct(
        public string $outcome,
        public ?\DateTimeImmutable $expiry,
        public ?string $code,
        /** PV-331: the registrar's id for the registrant contact, for VerificationReader only; never kept. */
        public ?string $registrantHandle = null,
    ) {
    }

    public static function found(\DateTimeImmutable $expiry, ?string $registrantHandle = null): self
    {
        return new self(self::FOUND, $expiry->setTimezone(new \DateTimeZone('UTC')), null, $registrantHandle);
    }

    public static function notAtRegistrar(): self
    {
        return new self(self::NOT_AT_REGISTRAR, null, null);
    }

    /** One of the four fixed unknown codes; anything else is a programming error. */
    public static function unknown(string $code): self
    {
        if (!in_array($code, self::CODES, true)) {
            throw new \InvalidArgumentException('Unknown reading code.');
        }

        return new self(self::UNKNOWN, null, $code);
    }

    /** The code kept for this reading: the outcome, or the unknown code. */
    public function storedCode(): string
    {
        return $this->code ?? $this->outcome;
    }

    /** PV-308: a credential problem stops that registrar's reads for the run. */
    public function stopsRegistrar(): bool
    {
        return in_array($this->code, [self::CREDENTIAL_MISSING, self::UNAUTHORISED, self::RATE_LIMITED], true);
    }

    /**
     * PV-145: the renewal check answered from this reading, exactly as each
     * registrar's `confirm` answered before the reading existed.
     */
    public function renewalOutcome(RenewalRequest $request): JobOutcome
    {
        return match (true) {
            $this->outcome === self::FOUND && $this->expiry !== null && $request->confirmedBy($this->expiry) => JobOutcome::succeeded(),
            $this->outcome === self::NOT_AT_REGISTRAR => JobOutcome::needsStaff('domain_not_at_registrar'),
            $this->code === self::CREDENTIAL_MISSING, $this->code === self::UNAUTHORISED => JobOutcome::needsStaff((string) $this->code),
            $this->code === self::RATE_LIMITED => JobOutcome::retry(self::RATE_LIMITED),
            default => JobOutcome::retryUncertain('renewal_unconfirmed'),
        };
    }
}
