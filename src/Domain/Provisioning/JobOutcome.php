<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Provisioning;

/**
 * What a handler reports for one attempt (THREAT-MODEL-PROVISIONING.md PV-8):
 * succeeded, retry (transient), failed (permanent and certain that nothing
 * was bought), needs_staff, deferred (not attempted, PV-52) or waiting (the
 * provider confirmed the work is under way and will finish later, PV-266).
 * Only a fixed code and an optional short provider reference are kept, never
 * provider text.
 */
final readonly class JobOutcome
{
    public const string SUCCEEDED = 'succeeded';
    public const string RETRY = 'retry';
    public const string FAILED = 'failed';
    public const string NEEDS_STAFF = 'needs_staff';
    /** PV-52: not attempted (the registrar's breaker is open); due again later, the attempt is given back. */
    public const string DEFERRED = 'deferred';
    /** PV-52: the longest deferral, so a bad value cannot park a job for days. */
    public const int MAX_DEFER_SECONDS = 7200;
    /**
     * PV-266: the provider confirmed the work is under way (a transfer pending at the registry). The attempt is
     * given back, the job is no longer uncertain, and it wakes after the given seconds to read the status again.
     */
    public const string WAITING = 'waiting';
    /** PV-266: the longest wait between status reads (DOM-010: every 6 hours). */
    public const int MAX_WAIT_SECONDS = 21600;
    private const string CODE = '/^[a-z][a-z_]{0,31}$/';
    private const string REF = '/^[A-Za-z0-9._:-]{1,64}$/';

    /** @param self::SUCCEEDED|self::RETRY|self::FAILED|self::NEEDS_STAFF|self::DEFERRED|self::WAITING $result */
    private function __construct(
        public string $result,
        public ?string $code,
        public ?string $providerRef,
        public bool $uncertain = false,
        public ?int $deferSeconds = null,
    ) {
    }

    public static function succeeded(?string $providerRef = null): self
    {
        return new self(self::SUCCEEDED, null, $providerRef !== null && preg_match(self::REF, $providerRef) === 1 ? $providerRef : null);
    }

    public static function retry(string $code): self
    {
        return new self(self::RETRY, self::code($code), null);
    }

    /** A transient failure after a call that may have reached the provider (PV-22): the next attempt must check first. */
    public static function retryUncertain(string $code): self
    {
        return new self(self::RETRY, self::code($code), null, true);
    }

    public static function failed(string $code): self
    {
        return new self(self::FAILED, self::code($code), null);
    }

    public static function needsStaff(string $code): self
    {
        return new self(self::NEEDS_STAFF, self::code($code), null);
    }

    /** PV-52: nothing was sent to the provider; run again after the given seconds (1 to MAX_DEFER_SECONDS). */
    public static function deferred(string $code, int $seconds): self
    {
        return new self(self::DEFERRED, self::code($code), null, false, max(1, min(self::MAX_DEFER_SECONDS, $seconds)));
    }

    /** PV-266: under way at the provider; read the status again after the given seconds (60 to MAX_WAIT_SECONDS). */
    public static function waiting(string $code, int $seconds): self
    {
        return new self(self::WAITING, self::code($code), null, false, max(60, min(self::MAX_WAIT_SECONDS, $seconds)));
    }

    /** Anything that is not a fixed code is replaced, so provider text never reaches the job table. */
    private static function code(string $code): string
    {
        return preg_match(self::CODE, $code) === 1 ? $code : 'invalid_code';
    }
}
