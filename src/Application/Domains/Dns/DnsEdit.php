<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Domain\Dns\DnsRecord;

/** One checked change to a zone, as the store applies it under the domain's lock (DM-15). */
final readonly class DnsEdit
{
    public const string ADD = 'add';
    public const string UPDATE = 'update';
    public const string DELETE = 'delete';

    /** @param self::ADD|self::UPDATE|self::DELETE $kind */
    private function __construct(
        public string $kind,
        public string $domainId,
        public string $accountId,
        public string $actorId,
        public ?string $recordId,
        public ?DnsRecord $record,
        public \DateTimeImmutable $now,
    ) {
    }

    public static function add(string $domainId, string $accountId, string $actorId, DnsRecord $record, \DateTimeImmutable $now): self
    {
        return new self(self::ADD, $domainId, $accountId, $actorId, null, $record, $now);
    }

    public static function update(string $domainId, string $accountId, string $actorId, string $recordId, DnsRecord $record, \DateTimeImmutable $now): self
    {
        return new self(self::UPDATE, $domainId, $accountId, $actorId, $recordId, $record, $now);
    }

    public static function delete(string $domainId, string $accountId, string $actorId, string $recordId, \DateTimeImmutable $now): self
    {
        return new self(self::DELETE, $domainId, $accountId, $actorId, $recordId, null, $now);
    }
}
