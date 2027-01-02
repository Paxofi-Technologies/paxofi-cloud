<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Abuse;

use PaxofiCloud\Domain\Abuse\AbuseKind;
use PaxofiCloud\Domain\Abuse\AbuseResult;
use PaxofiCloud\Domain\Abuse\AbuseState;

/** One report (THREAT-MODEL-ABUSE-REPORTS.md). What was reported never changes; only its state does (AB-14). */
final readonly class AbuseReport
{
    private const string ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function __construct(
        public string $id,
        public string $reference,
        public AbuseKind $kind,
        public string $address,
        public ?string $host,
        public string $details,
        public string $reporterName,
        public string $reporterEmail,
        public ?string $enteredBy,
        public AbuseState $state,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $dueAt,
        public ?string $takenBy = null,
        public ?\DateTimeImmutable $takenAt = null,
        public ?string $closedBy = null,
        public ?\DateTimeImmutable $closedAt = null,
        public ?AbuseResult $result = null,
        public ?string $note = null,
    ) {
    }

    /** @param array{kind: AbuseKind, address: string, host: ?string, details: string, name: string, email: string} $said */
    public static function received(array $said, ?string $enteredBy, \DateTimeImmutable $now): self
    {
        $reference = 'A-';
        for ($i = 0; $i < 8; ++$i) {
            $reference .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return new self(bin2hex(random_bytes(16)), $reference, $said['kind'], $said['address'], $said['host'], $said['details'], $said['name'], $said['email'], $enteredBy, AbuseState::Open, $now, $said['kind']->dueAt($now));
    }

    public function taken(string $staffId, \DateTimeImmutable $now): self
    {
        return $this->with(AbuseState::Taken, $staffId, $now);
    }

    /** Closing one that nobody took counts as taking it. */
    public function closed(string $staffId, AbuseResult $result, string $note, \DateTimeImmutable $now): self
    {
        return $this->with(AbuseState::Closed, $this->takenBy ?? $staffId, $this->takenAt ?? $now, $staffId, $now, $result, $note);
    }

    public function overdue(\DateTimeImmutable $now): bool
    {
        return $this->state === AbuseState::Open && $this->dueAt <= $now;
    }

    private function with(AbuseState $state, string $takenBy, \DateTimeImmutable $takenAt, ?string $closedBy = null, ?\DateTimeImmutable $closedAt = null, ?AbuseResult $result = null, ?string $note = null): self
    {
        return new self($this->id, $this->reference, $this->kind, $this->address, $this->host, $this->details, $this->reporterName, $this->reporterEmail, $this->enteredBy, $state, $this->createdAt, $this->dueAt, $takenBy, $takenAt, $closedBy, $closedAt, $result, $note);
    }
}
