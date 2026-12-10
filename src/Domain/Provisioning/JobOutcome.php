<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Provisioning;

/**
 * What a handler reports for one attempt (THREAT-MODEL-PROVISIONING.md PV-8):
 * succeeded, retry (transient), failed (permanent and certain that nothing
 * was bought) or needs_staff. Only a fixed code and an optional short
 * provider reference are kept, never provider text.
 */
final readonly class JobOutcome
{
    public const string SUCCEEDED = 'succeeded';
    public const string RETRY = 'retry';
    public const string FAILED = 'failed';
    public const string NEEDS_STAFF = 'needs_staff';
    private const string CODE = '/^[a-z][a-z_]{0,31}$/';
    private const string REF = '/^[A-Za-z0-9._:-]{1,64}$/';

    /** @param self::* $result */
    private function __construct(
        public string $result,
        public ?string $code,
        public ?string $providerRef,
        public bool $uncertain = false,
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

    /** Anything that is not a fixed code is replaced, so provider text never reaches the job table. */
    private static function code(string $code): string
    {
        return preg_match(self::CODE, $code) === 1 ? $code : 'invalid_code';
    }
}
