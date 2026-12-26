<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\DnsRecordInvalid;
use PaxofiCloud\Domain\Dns\DnsZoneRules;
use PaxofiCloud\Domain\Dns\EmailSetup;
use PaxofiCloud\Domain\Dns\HostingRecords;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Dns\SpfRule;

/**
 * What setting up an email service, or pointing a domain to our hosting, does
 * to a zone (THREAT-MODEL-PROVISIONING.md PV-368 to PV-371): the records added, the sender rule changed and the
 * records removed. The preview and the store both use this, so what is
 * written is what was shown.
 */
final readonly class EmailSetupPlan
{
    public const string SPF_MULTIPLE = 'dns_spf_multiple';
    public const string SPF_TOO_MANY = 'dns_spf_too_many';

    /**
     * @param list<DnsRecord> $added
     * @param list<ZoneRecord> $removed
     * @param array{ZoneRecord, DnsRecord}|null $changed the sender rule, before and after
     */
    private function __construct(public ?string $refusal, public array $added = [], public array $removed = [], public ?array $changed = null)
    {
    }

    /** @param list<ZoneRecord> $existing every record of the domain's zone */
    public static function decide(OwnedDomain $domain, array $existing, EmailSetup $setup, int $maxRecords, \DateTimeImmutable $now): self
    {
        if (DnsEditPlan::unavailable($domain, $now) !== null) {
            return new self(DnsEditResult::UNAVAILABLE);
        }
        $added = [];
        $removed = [];
        $mail = array_values(array_filter($existing, static fn (ZoneRecord $z): bool => $z->record->name === DnsRecord::APEX && $z->record->type === RecordType::MX));
        if (!$setup->keeps(array_map(static fn (ZoneRecord $z): DnsRecord => $z->record, $mail))) {
            self::replace($mail, $setup->mail, $added, $removed);
        }
        foreach ($setup->owned as $record) {
            self::replace(array_values(array_filter($existing, static fn (ZoneRecord $z): bool => $z->record->name === $record->name)), [$record], $added, $removed);
        }

        $text = array_values(array_filter($existing, static fn (ZoneRecord $z): bool => $z->record->name === DnsRecord::APEX && $z->record->type === RecordType::TXT));
        // The domain's text records share one TTL; a new one takes it, so the others stay as they are.
        $ttl = $text === [] ? DnsRecord::DEFAULT_TTL : $text[0]->record->ttl;
        if ($setup->verification !== null) {
            self::replace(
                array_values(array_filter($text, static fn (ZoneRecord $z): bool => $z->record->sameRecord($setup->verification))),
                [$setup->verification->withTtl($ttl)],
                $added,
                $removed,
            );
        }
        $rules = array_values(array_filter($text, static fn (ZoneRecord $z): bool => SpfRule::is($z->record)));
        if (count($rules) > 1) {
            return new self(self::SPF_MULTIPLE);
        }
        $changed = null;
        $before = $rules[0] ?? null;
        $rule = $before === null ? 'v=spf1 include:' . $setup->sender . ' ' . $setup->closing : SpfRule::allowing($before->record->content, $setup->sender);
        if ($before === null || $rule !== $before->record->content) {
            if (SpfRule::lookups($rule) > SpfRule::MAX_LOOKUPS) {
                return new self(self::SPF_TOO_MANY);
            }
            try {
                $after = DnsRecord::parse(['type' => 'TXT', 'value' => $rule, 'ttl' => $ttl], $domain->name);
            } catch (DnsRecordInvalid) {
                return new self(self::SPF_TOO_MANY);
            }
            if ($before === null) {
                $added[] = $after;
            } else {
                $changed = [$before, $after];
            }
        }

        if (count($existing) - count($removed) + count($added) > $maxRecords) {
            return new self(DnsEditResult::ZONE_FULL);
        }
        $left = array_map(static fn (ZoneRecord $z): DnsRecord => $z->record, array_values(array_filter($existing, static fn (ZoneRecord $z): bool => !in_array($z, $removed, true))));
        foreach ($added as $record) {
            $refusal = DnsZoneRules::refusal($left, $record);
            if ($refusal !== null) {
                return new self($refusal);
            }
        }

        return new self(null, $added, $removed, $changed);
    }

    /**
     * THREAT-MODEL-HOSTING.md HO-21, HO-38: what sending the domain to our
     * hosting does. Only the website's address records and, when asked, the
     * mail servers are touched; other records at those names stay.
     *
     * @param list<ZoneRecord> $existing every record of the domain's zone
     */
    public static function forHosting(OwnedDomain $domain, array $existing, HostingRecords $wanted, int $maxRecords, \DateTimeImmutable $now): self
    {
        if (!DnsEditPlan::answersFor($domain, $now)) {
            return new self(DnsEditResult::UNAVAILABLE);
        }
        $added = [];
        $removed = [];
        $at = static fn (string $name, RecordType ...$types): array => array_values(array_filter($existing, static fn (ZoneRecord $z): bool => $z->record->name === $name && in_array($z->record->type, $types, true)));
        self::replace($at(DnsRecord::APEX, RecordType::A, RecordType::AAAA), [$wanted->site], $added, $removed);
        $www = $at($wanted->www->name, RecordType::A, RecordType::AAAA, RecordType::CNAME);
        // www that already follows the domain itself needs nothing.
        if (count($www) !== 1 || $www[0]->record->type !== RecordType::CNAME || $www[0]->record->content !== $domain->name) {
            self::replace($www, [$wanted->www], $added, $removed);
        }
        if ($wanted->mail !== null) {
            self::replace($at(DnsRecord::APEX, RecordType::MX), [$wanted->mail], $added, $removed);
        }
        if (count($existing) - count($removed) + count($added) > $maxRecords) {
            return new self(DnsEditResult::ZONE_FULL);
        }

        return new self(null, $added, $removed);
    }

    public function upToDate(): bool
    {
        return $this->added === [] && $this->removed === [] && $this->changed === null;
    }

    /** PV-368: identifies exactly this plan; the ids tie it to these records and not to equal ones added later. */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            array_map(static fn (DnsRecord $r): array => $r->fields(), $this->added),
            array_map(static fn (ZoneRecord $z): array => [$z->id, $z->record->fields()], $this->removed),
            $this->changed === null ? null : [$this->changed[0]->id, $this->changed[0]->record->fields(), $this->changed[1]->fields()],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The record sets that change, by name and type. Sets that lose a record
     * come first: a CNAME can only be served once other records at its name
     * are gone (PV-372).
     *
     * @return list<array{0: string, 1: RecordType}>
     */
    public function sets(): array
    {
        $sets = [];
        $records = array_map(static fn (ZoneRecord $z): DnsRecord => $z->record, $this->removed);
        foreach ([...$records, ...$this->added, ...($this->changed === null ? [] : [$this->changed[1]])] as $record) {
            $sets[$record->name . '|' . $record->type->value] = [$record->name, $record->type];
        }

        return array_values($sets);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'added' => array_map(static fn (DnsRecord $r): array => $r->fields(), $this->added),
            'removed' => array_map(static fn (ZoneRecord $z): array => $z->record->fields(), $this->removed),
            'changed' => $this->changed === null ? null : ['before' => $this->changed[0]->record->fields(), 'after' => $this->changed[1]->fields()],
            'up_to_date' => $this->upToDate(),
            'plan' => $this->fingerprint(),
        ];
    }

    /**
     * Keeps the records that are already right, adds the missing ones and removes the rest.
     *
     * @param list<ZoneRecord> $current
     * @param list<DnsRecord> $wanted
     * @param list<DnsRecord> $added
     * @param list<ZoneRecord> $removed
     */
    private static function replace(array $current, array $wanted, array &$added, array &$removed): void
    {
        $kept = [];
        foreach ($current as $z) {
            $same = array_filter($wanted, static fn (DnsRecord $w): bool => $w->sameRecord($z->record));
            if ($same === []) {
                $removed[] = $z;
            } else {
                $kept[] = $z->record;
            }
        }
        foreach ($wanted as $record) {
            if (array_filter($kept, static fn (DnsRecord $k): bool => $k->sameRecord($record)) === []) {
                $added[] = $kept === [] ? $record : $record->withTtl($kept[0]->ttl);
            }
        }
    }
}
