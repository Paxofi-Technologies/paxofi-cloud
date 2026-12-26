<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** One account's proof that it controls a domain held elsewhere (THREAT-MODEL-HOSTING.md HO-8). */
final readonly class HostingDomainProof
{
    public const string VERIFIED = 'verified';
    public const string MISSING = 'record_missing';
    public const string NO_ANSWER = 'no_answer';
    /** How long a good reading counts for a new order; it is read again before the account is created. */
    public const int VALID_SECONDS = 86_400;

    public function __construct(
        public string $id,
        public string $accountId,
        public string $domain,
        public string $token,
        public ?\DateTimeImmutable $checkRequestedAt = null,
        public ?\DateTimeImmutable $checkedAt = null,
        public ?string $lastCode = null,
        public ?\DateTimeImmutable $verifiedAt = null,
    ) {
    }

    public static function recordName(string $domain): string
    {
        return '_paxoficloud.' . $domain;
    }

    public static function recordValue(string $token): string
    {
        return 'paxoficloud-verify=' . $token;
    }

    public function holds(\DateTimeImmutable $now): bool
    {
        return $this->verifiedAt !== null && $now->getTimestamp() - $this->verifiedAt->getTimestamp() < self::VALID_SECONDS;
    }

    /** @return array{domain: string, record: array{type: string, name: string, value: string}, state: string, checked_at: ?string} */
    public function toArray(\DateTimeImmutable $now): array
    {
        return [
            'domain' => $this->domain,
            'record' => ['type' => 'TXT', 'name' => self::recordName($this->domain), 'value' => self::recordValue($this->token)],
            'state' => match (true) {
                $this->checkRequestedAt !== null => 'checking',
                $this->holds($now) => self::VERIFIED,
                // A good reading that is too old has to be repeated.
                $this->lastCode === self::VERIFIED, $this->lastCode === null => 'waiting',
                default => $this->lastCode,
            },
            'checked_at' => $this->checkedAt?->format(\DATE_ATOM),
        ];
    }
}
