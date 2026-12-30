<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Outside;

use PaxofiCloud\Application\Domains\Dns\ZoneHolder;

/** A domain registered with another company whose DNS a customer keeps with us (THREAT-MODEL-PROVISIONING.md §4.51). */
final readonly class OutsideDomain implements ZoneHolder
{
    public const string VERIFIED = 'verified';
    public const string MISSING = 'record_missing';
    public const string NO_ANSWER = 'no_answer';
    /** PV-404: the name is registered through us, or on hold for abuse. */
    public const string HELD = 'held_here';

    public const string UNVERIFIED = 'outside_unverified';
    public const string SUSPENDED = 'outside_suspended';
    public const string REGISTERED_HERE = 'outside_registered_here';

    /** PV-408: how long a domain that does not use our name servers is kept. */
    public const int KEPT_DAYS = 30;

    public function __construct(
        public string $id,
        public string $accountId,
        public string $name,
        public bool $simulated,
        public string $token,
        public string $addedBy,
        public \DateTimeImmutable $addedAt,
        public ?\DateTimeImmutable $checkRequestedAt = null,
        public ?string $lastCode = null,
        public ?\DateTimeImmutable $verifiedAt = null,
        /** Null until its name servers were read. */
        public ?bool $usesOurs = null,
        public ?\DateTimeImmutable $usedOursAt = null,
        public ?\DateTimeImmutable $suspendedAt = null,
        public ?string $suspendedBy = null,
        /** The name is now held as a registered domain here, by any account. */
        public bool $registeredHere = false,
    ) {
    }

    public static function recordName(string $name): string
    {
        return '_paxoficloud.' . $name;
    }

    public static function recordValue(string $token): string
    {
        return 'paxoficloud-dns=' . $token;
    }

    public function zoneUnavailable(\DateTimeImmutable $now): ?string
    {
        return match (true) {
            $this->verifiedAt === null => self::UNVERIFIED,
            $this->suspendedAt !== null => self::SUSPENDED,
            $this->registeredHere => self::REGISTERED_HERE,
            default => null,
        };
    }

    public function zoneAnswers(\DateTimeImmutable $now): bool
    {
        // The records are meant to be entered before the name servers are changed.
        return $this->zoneUnavailable($now) === null;
    }

    /** PV-408: when it is removed if it does not use our name servers by then; null while it does or that is not known. */
    public function removedAfter(): ?\DateTimeImmutable
    {
        return $this->verifiedAt === null || $this->usesOurs !== false || $this->suspendedAt !== null
            ? null
            : max($this->verifiedAt, $this->usedOursAt ?? $this->verifiedAt)->modify('+' . self::KEPT_DAYS . ' days');
    }

    /** @return array<string, mixed> for the customer; never who suspended it or why */
    public function toArray(\DateTimeImmutable $now): array
    {
        return [
            'id' => $this->id,
            'domain' => $this->name,
            'state' => match (true) {
                $this->suspendedAt !== null => 'suspended',
                $this->registeredHere && $this->verifiedAt !== null => 'registered_here',
                $this->verifiedAt !== null => self::VERIFIED,
                $this->checkRequestedAt !== null => 'checking',
                default => $this->lastCode ?? 'waiting',
            },
            'record' => ['type' => 'TXT', 'name' => self::recordName($this->name), 'value' => self::recordValue($this->token)],
            'uses_our_nameservers' => $this->usesOurs,
            'removed_after' => $this->removedAfter()?->format(\DATE_ATOM),
            'editable' => $this->zoneUnavailable($now) === null,
        ];
    }
}
