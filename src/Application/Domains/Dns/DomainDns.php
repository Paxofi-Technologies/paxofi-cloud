<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingReadingStore;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainStore;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\DnsRecordInvalid;
use PaxofiCloud\Domain\Dns\EmailSetup;
use PaxofiCloud\Domain\Dns\HostingRecords;
use PaxofiCloud\Domain\Dns\RecordType;

/**
 * A customer's DNS records (domain management threat model DM-1, DM-2,
 * DM-4, DM-14 to DM-16). The caller has checked the session and the route's
 * permission: `domains.view` to read, `domains.manage` to change. The
 * domain is loaded by its id and the session's account together, so another
 * account's domain is the same 404 as an unknown one. Nothing here calls
 * the DNS servers: each change is queued for the provider worker.
 */
final readonly class DomainDns
{
    /** D-4: records per zone. */
    public const int MAX_RECORDS = 500;
    /** D-4: record set changes per account in WINDOW_SECONDS. */
    public const int LIMIT = 120;
    public const int WINDOW_SECONDS = 3600;
    /** HO-38: when the hosting page looks again after its records are set. */
    private const int LOOK_AGAIN_SECONDS = 120;
    private const string ID = '/^[a-f0-9]{32}$/D';
    private const string PLAN = '/^[a-f0-9]{64}$/D';

    public function __construct(
        private DnsZoneStore $store,
        private DomainPrivacyStore $domains,
        private Clock $clock,
        private AuditTrail $audit,
        /** The hosting of the account's domains (THREAT-MODEL-HOSTING.md HO-38). */
        private ?HostingReadingStore $hosting = null,
        /** PV-405: domains registered elsewhere whose DNS is kept with us. */
        private ?OutsideDomainStore $outside = null,
    ) {
    }

    private function own(string $accountId, string $domainId): ?ZoneHolder
    {
        return $this->domains->find($accountId, $domainId) ?? $this->outside?->find($accountId, $domainId);
    }

    /** @throws DomainDnsRefused */
    public function view(string $accountId, mixed $domainId): DnsZoneView
    {
        if (!is_string($domainId) || preg_match(self::ID, $domainId) !== 1) {
            throw new DomainDnsRefused(DomainDnsRefused::MALFORMED);
        }
        $domain = $this->own($accountId, $domainId) ?? throw new DomainDnsRefused(DomainDnsRefused::NOT_FOUND);

        return $this->zone($domain);
    }

    /**
     * @param array<array-key, mixed> $input domain_id and the record's fields
     * @throws DomainDnsRefused
     */
    public function add(string $identityId, string $accountId, ClientContext $client, array $input): DnsZoneView
    {
        return $this->edit(DnsEdit::ADD, $identityId, $accountId, $client, $input);
    }

    /**
     * @param array<array-key, mixed> $input domain_id, record_id and the record's new fields
     * @throws DomainDnsRefused
     */
    public function update(string $identityId, string $accountId, ClientContext $client, array $input): DnsZoneView
    {
        return $this->edit(DnsEdit::UPDATE, $identityId, $accountId, $client, $input);
    }

    /**
     * @param array<array-key, mixed> $input domain_id, record_id
     * @throws DomainDnsRefused
     */
    public function delete(string $identityId, string $accountId, ClientContext $client, array $input): DnsZoneView
    {
        return $this->edit(DnsEdit::DELETE, $identityId, $accountId, $client, $input);
    }

    /**
     * PV-368: what setting up an email service would add, change and remove.
     * Writes nothing.
     *
     * @param array<array-key, mixed> $input domain_id, provider and the fields it takes
     * @return array<string, mixed>
     * @throws DomainDnsRefused
     */
    public function previewEmail(string $accountId, array $input): array
    {
        $domainId = self::emailDomain($input, []);
        $domain = $this->own($accountId, $domainId) ?? throw new DomainDnsRefused(DomainDnsRefused::NOT_FOUND);
        try {
            $setup = EmailSetup::parse($input, $domain->name);
        } catch (DnsRecordInvalid $e) {
            throw new DomainDnsRefused(DomainDnsRefused::INVALID, 0, $e->errors);
        }
        $plan = EmailSetupPlan::decide($domain, $this->store->records($domain->id), $setup, self::MAX_RECORDS, $this->clock->now());
        if ($plan->refusal !== null) {
            throw new DomainDnsRefused($plan->refusal);
        }

        return $plan->toArray();
    }

    /**
     * PV-366 to PV-373: applies the plan the customer saw.
     *
     * @param array<array-key, mixed> $input the preview's fields, its plan, and replace when records are removed
     * @throws DomainDnsRefused
     */
    public function setUpEmail(string $identityId, string $accountId, ClientContext $client, array $input): DnsZoneView
    {
        $domainId = self::emailDomain($input, ['plan', 'replace']);
        $seen = $input['plan'] ?? null;
        $replace = $input['replace'] ?? false;
        if (!is_string($seen) || preg_match(self::PLAN, $seen) !== 1 || !is_bool($replace)) {
            throw new DomainDnsRefused(DomainDnsRefused::MALFORMED);
        }
        $actor = ['actor' => $identityId, 'domain' => $domainId];
        $domain = $this->own($accountId, $domainId);
        if ($domain === null) {
            throw $this->refused($client, $accountId, $actor, DomainDnsRefused::NOT_FOUND);
        }
        try {
            $setup = EmailSetup::parse($input, $domain->name);
        } catch (DnsRecordInvalid $e) {
            throw $this->refused($client, $accountId, $actor, DomainDnsRefused::INVALID, 0, $e->errors);
        }
        $edit = new EmailSetupEdit($domainId, $accountId, $identityId, $setup, $seen, $replace, $this->clock->now());
        $result = $this->store->applyEmailSetup($edit, self::MAX_RECORDS, self::LIMIT, self::WINDOW_SECONDS);
        $plan = $result->emailPlan;
        if ($result->result !== DnsEditResult::APPLIED || $plan === null) {
            throw $this->refused($client, $accountId, $actor, $result->result, $result->retryAfter);
        }
        // PV-373: the provider's code and counts only.
        $this->audit->record(AuditEventType::DOMAIN_DNS_EMAIL_SET_UP, AuditEvent::SUCCESS, $client, $identityId, $accountId, $actor + [
            'provider' => $setup->provider->value,
            'added' => count($plan->added),
            'changed' => $plan->changed === null ? 0 : 1,
            'removed' => count($plan->removed),
            'changes' => count($result->changeIds),
        ]);

        return $this->zone($domain);
    }

    /**
     * THREAT-MODEL-HOSTING.md HO-38: what sending the domain to its hosting
     * would add and remove. Writes nothing. Without `mail`, email moves only
     * when the domain has no mail servers yet.
     *
     * @param array<array-key, mixed> $input domain_id and, optionally, mail
     * @return array<string, mixed>
     * @throws DomainDnsRefused
     */
    public function previewHosting(string $accountId, array $input): array
    {
        $mail = $input['mail'] ?? null;
        if (array_diff(array_keys($input), ['domain_id', 'mail']) !== [] || ($mail !== null && !is_bool($mail))) {
            throw new DomainDnsRefused(DomainDnsRefused::MALFORMED);
        }
        $domain = $this->own($accountId, self::id($input['domain_id'] ?? null)) ?? throw new DomainDnsRefused(DomainDnsRefused::NOT_FOUND);
        $hosted = $this->hosting?->site($accountId, $domain->name) ?? throw new DomainDnsRefused(DomainDnsRefused::NOT_HOSTED);
        $records = $this->store->records($domain->id);
        $ours = HostingRecords::mailRecord($domain->name);
        $elsewhere = array_filter($records, static fn (ZoneRecord $z): bool => $z->record->name === DnsRecord::APEX && $z->record->type === RecordType::MX && !$z->record->sameRecord($ours)) !== [];
        $asked = $mail !== null;
        $mail ??= !$elsewhere;
        $decide = fn (bool $mail): EmailSetupPlan => EmailSetupPlan::forHosting($domain, $records, new HostingRecords($domain->name, $hosted, $mail), self::MAX_RECORDS, $this->clock->now());
        $plan = $decide($mail);
        if (!$asked && in_array($plan->refusal, [EmailSetupPlan::SPF_MULTIPLE, EmailSetupPlan::SPF_TOO_MANY], true)) {
            // A sender rule only the customer can sort out must not keep the website from moving.
            $mail = false;
            $plan = $decide($mail);
        }
        if ($plan->refusal !== null) {
            throw new DomainDnsRefused($plan->refusal);
        }

        return $plan->toArray() + ['mail' => $mail, 'mail_elsewhere' => $elsewhere];
    }

    /**
     * HO-38: applies the plan the customer saw.
     *
     * @param array<array-key, mixed> $input domain_id, mail, the preview's plan, and replace when records are removed
     * @throws DomainDnsRefused
     */
    public function setUpHosting(string $identityId, string $accountId, ClientContext $client, array $input): DnsZoneView
    {
        $mail = $input['mail'] ?? null;
        $seen = $input['plan'] ?? null;
        $replace = $input['replace'] ?? false;
        if (array_diff(array_keys($input), ['domain_id', 'mail', 'plan', 'replace']) !== [] || !is_bool($mail) || !is_bool($replace) || !is_string($seen) || preg_match(self::PLAN, $seen) !== 1) {
            throw new DomainDnsRefused(DomainDnsRefused::MALFORMED);
        }
        $domainId = self::id($input['domain_id'] ?? null);
        $actor = ['actor' => $identityId, 'domain' => $domainId];
        $domain = $this->own($accountId, $domainId) ?? throw $this->refused($client, $accountId, $actor, DomainDnsRefused::NOT_FOUND);
        $hosted = $this->hosting?->site($accountId, $domain->name) ?? throw $this->refused($client, $accountId, $actor, DomainDnsRefused::NOT_HOSTED);
        $now = $this->clock->now();
        $edit = new EmailSetupEdit($domainId, $accountId, $identityId, new HostingRecords($domain->name, $hosted, $mail), $seen, $replace, $now);
        $result = $this->store->applyEmailSetup($edit, self::MAX_RECORDS, self::LIMIT, self::WINDOW_SECONDS);
        $plan = $result->emailPlan;
        if ($result->result !== DnsEditResult::APPLIED || $plan === null) {
            throw $this->refused($client, $accountId, $actor, $result->result, $result->retryAfter);
        }
        $this->audit->record(AuditEventType::DOMAIN_DNS_HOSTING_SET_UP, AuditEvent::SUCCESS, $client, $identityId, $accountId, $actor + [
            'mail' => $mail,
            'added' => count($plan->added),
            'changed' => $plan->changed === null ? 0 : 1,
            'removed' => count($plan->removed),
            'changes' => count($result->changeIds),
        ]);
        $this->hosting->checkBy($accountId, $domain->name, $now->modify('+' . self::LOOK_AGAIN_SECONDS . ' seconds'));

        return $this->zone($domain);
    }

    /**
     * @param array<array-key, mixed> $input
     * @param list<string> $more fields this call takes besides the set-up's own
     */
    private static function emailDomain(array $input, array $more): string
    {
        if (array_diff(array_keys($input), ['domain_id', 'provider', ...EmailSetup::FIELDS, ...$more]) !== []) {
            throw new DomainDnsRefused(DomainDnsRefused::MALFORMED);
        }

        return self::id($input['domain_id'] ?? null);
    }

    /**
     * @param DnsEdit::ADD|DnsEdit::UPDATE|DnsEdit::DELETE $kind
     * @param array<array-key, mixed> $input
     */
    private function edit(string $kind, string $identityId, string $accountId, ClientContext $client, array $input): DnsZoneView
    {
        $required = $kind === DnsEdit::ADD ? ['domain_id'] : ['domain_id', 'record_id'];
        $allowed = $kind === DnsEdit::DELETE ? $required : [...$required, ...DnsRecord::FIELDS];
        if (array_diff($required, array_keys($input)) !== [] || array_diff(array_keys($input), $allowed) !== []) {
            throw new DomainDnsRefused(DomainDnsRefused::MALFORMED);
        }
        $domainId = self::id($input['domain_id'] ?? null);
        if ($kind !== DnsEdit::ADD) {
            self::id($input['record_id'] ?? null);
        }
        $actor = ['actor' => $identityId, 'domain' => $domainId];
        $domain = $this->own($accountId, $domainId);
        if ($domain === null) {
            throw $this->refused($client, $accountId, $actor, DomainDnsRefused::NOT_FOUND);
        }
        $now = $this->clock->now();
        if ($kind === DnsEdit::DELETE) {
            $edit = DnsEdit::delete($domainId, $accountId, $identityId, self::id($input['record_id'] ?? null), $now);
        } else {
            try {
                $record = DnsRecord::parse(array_intersect_key($input, array_flip(DnsRecord::FIELDS)), $domain->name);
            } catch (DnsRecordInvalid $e) {
                throw $this->refused($client, $accountId, $actor, DomainDnsRefused::INVALID, 0, $e->errors);
            }
            $edit = $kind === DnsEdit::ADD
                ? DnsEdit::add($domainId, $accountId, $identityId, $record, $now)
                : DnsEdit::update($domainId, $accountId, $identityId, self::id($input['record_id'] ?? null), $record, $now);
        }
        $result = $this->store->apply($edit, self::MAX_RECORDS, self::LIMIT, self::WINDOW_SECONDS);
        if ($result->result !== DnsEditResult::APPLIED || $result->recordId === null) {
            throw $this->refused($client, $accountId, $actor, $result->result, $result->retryAfter);
        }
        // DM-4: ids, the type code and a count only; never the name or the value.
        $details = $actor + ['record' => $result->recordId, 'changes' => count($result->changeIds)];
        if ($edit->record !== null) {
            $details['type'] = $edit->record->type->code();
        }
        $type = match ($kind) {
            DnsEdit::ADD => AuditEventType::DOMAIN_DNS_RECORD_ADDED,
            DnsEdit::UPDATE => AuditEventType::DOMAIN_DNS_RECORD_UPDATED,
            DnsEdit::DELETE => AuditEventType::DOMAIN_DNS_RECORD_DELETED,
        };
        $this->audit->record($type, AuditEvent::SUCCESS, $client, $identityId, $accountId, $details);

        return $this->zone($domain);
    }

    private function zone(ZoneHolder $domain): DnsZoneView
    {
        return new DnsZoneView(
            $domain->id,
            $domain->name,
            $this->store->records($domain->id),
            $this->store->status($domain->id),
            DnsEditPlan::unavailable($domain, $this->clock->now()),
            self::MAX_RECORDS,
        );
    }

    /**
     * @param array<string, string> $actor
     * @param array<string, string> $errors
     */
    private function refused(ClientContext $client, string $accountId, array $actor, string $reason, int $retryAfter = 0, array $errors = []): DomainDnsRefused
    {
        $this->audit->record(AuditEventType::DOMAIN_DNS_CHANGE_REFUSED, AuditEvent::FAILURE, $client, $actor['actor'] ?? null, $accountId, $actor + ['reason' => $reason]);

        return new DomainDnsRefused($reason, $retryAfter, $errors);
    }

    /** @throws DomainDnsRefused when the value is not one of our 32-character hex ids */
    private static function id(mixed $value): string
    {
        if (!is_string($value) || preg_match(self::ID, $value) !== 1) {
            throw new DomainDnsRefused(DomainDnsRefused::MALFORMED);
        }

        return $value;
    }
}
