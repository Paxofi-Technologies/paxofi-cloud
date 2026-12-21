<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Sync;

/** One domain due for a read (PV-303): what we hold, and what the last reads said. */
final readonly class SyncDomain
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $name,
        public string $registrar,
        public bool $simulated,
        /** Our expiry: the latest renewal's, or the registration's. */
        public \DateTimeImmutable $expiresAt,
        public ?RegistryRead $last,
        /**
         * PV-331: the registrant's verification still matters (not .ng, and not
         * confirmed by a read since the registrar's 15 days last started).
         */
        public bool $wantsVerification = false,
    ) {
    }

    /** The key a reader is found by: registrar and kind (PV-309). */
    public function key(): string
    {
        return self::readerKey($this->registrar, $this->simulated);
    }

    public static function readerKey(string $registrar, bool $simulated): string
    {
        return ($simulated ? 'simulated:' : 'real:') . $registrar;
    }
}
