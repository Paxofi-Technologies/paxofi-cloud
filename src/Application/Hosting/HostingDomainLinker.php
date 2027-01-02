<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\HostingLinkStore;
use PaxofiCloud\Application\Contracts\HostingReadingStore;
use PaxofiCloud\Application\Contracts\ProvisioningNoticeStore;
use PaxofiCloud\Application\Domains\Dns\DnsEditPlan;
use PaxofiCloud\Application\Domains\Dns\DnsEditResult;
use PaxofiCloud\Application\Domains\Dns\DnsZoneStore;
use PaxofiCloud\Application\Domains\Dns\DomainDns;
use PaxofiCloud\Application\Domains\Dns\EmailSetupEdit;
use PaxofiCloud\Application\Domains\Dns\EmailSetupPlan;
use PaxofiCloud\Application\Domains\Dns\ZoneRecord;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\HostingRecords;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Dns\SpfRule;
use PaxofiCloud\Domain\Hosting\HostedMail;

/**
 * Connects a new domain to the hosting bought in the same order
 * (THREAT-MODEL-HOSTING.md HO-99 to HO-101): the records the customer's own
 * button adds (HO-38), added once. It never removes or changes a record, and
 * leaves a domain alone when the customer was there first.
 */
final readonly class HostingDomainLinker
{
    /** Who asked for the change, in the zone's history and the audit trail. */
    public const string ACTOR = 'system';
    private const int AT_ONCE = 20;
    private const int SOON_SECONDS = 300;
    private const int LATER_SECONDS = 1_800;
    private const int LOOK_AGAIN_SECONDS = 120;
    private const int GIVE_UP_SECONDS = 604_800;

    public function __construct(
        private HostingLinkStore $links,
        private DomainPrivacyStore $domains,
        private DnsZoneStore $zones,
        private HostingReadingStore $readings,
        private ProvisioningNoticeStore $owners,
        private EmailOutbox $outbox,
        private AuditTrail $audit,
        private SwitchReader $switches,
        private bool $dnsWrites,
        private bool $simulated,
        private Clock $clock,
        private Logger $logger,
    ) {
    }

    /** @return int services looked at */
    public function runOnce(): int
    {
        // HO-101: nothing is queued while DNS writes are off; the customer's button still works.
        if (!$this->dnsWrites || !$this->switches->isOn(OperatingSwitch::DnsWrites)) {
            return 0;
        }
        $due = $this->links->due($this->clock->now(), $this->simulated, self::AT_ONCE);
        foreach ($due as $link) {
            try {
                $this->step($link);
            } catch (\Throwable $e) {
                // One domain that cannot be read must not hold up the others.
                $this->logger->error('hosting.domain_link_failed', ['service' => $link->serviceId, 'error' => $e::class]);
                $this->links->later($link->serviceId, $this->in(self::LATER_SECONDS));
            }
        }

        return count($due);
    }

    private function step(HostingLink $link): void
    {
        $now = $this->clock->now();
        if ($link->here && !$link->told) {
            $this->tell($link);
        }
        if ($now->getTimestamp() - $link->activatedAt->getTimestamp() >= self::GIVE_UP_SECONDS) {
            $this->links->finish($link->serviceId, $link->connectedAt === null ? HostingLinkStore::GAVE_UP : HostingLinkStore::CONNECTED, $now);

            return;
        }
        if ($link->connectedAt !== null && $link->senderDone && $link->keyDone) {
            $link->here || $link->told
                ? $this->links->finish($link->serviceId, HostingLinkStore::CONNECTED, $now)
                : $this->links->later($link->serviceId, $this->in(self::SOON_SECONDS));

            return;
        }
        $domain = $this->domains->find($link->accountId, $link->domainId);
        if ($domain === null || !DnsEditPlan::answersFor($domain, $now)) {
            // HO-99: another company's name servers answer for it, or it cannot be changed now.
            $this->links->later($link->serviceId, $this->in(self::LATER_SECONDS));

            return;
        }
        $link->connectedAt === null ? $this->connect($link, $domain) : $this->completeEmail($link, $domain);
    }

    private function connect(HostingLink $link, OwnedDomain $domain): void
    {
        $now = $this->clock->now();
        $wanted = new HostingRecords($domain->name, $link->site, true);
        $records = $this->zones->records($domain->id);
        $plan = EmailSetupPlan::forHosting($domain, $records, $wanted, DomainDns::MAX_RECORDS, $now);
        // Everything already as it should be counts as connected: the customer pressed the button, or we were stopped halfway.
        if ($plan->refusal !== null || (!$plan->upToDate() && self::customerWasFirst($records, $wanted))) {
            $this->links->finish($link->serviceId, HostingLinkStore::LEFT_ALONE, $now);

            return;
        }
        if (!$plan->upToDate() && !$this->add($link, $domain, $wanted, $plan)) {
            $this->links->later($link->serviceId, $this->in(self::SOON_SECONDS));

            return;
        }
        $this->links->connected($link->serviceId, $link->site->mail !== null, $link->site->mail?->key !== null, $now, $this->in(self::SOON_SECONDS));
    }

    /** HO-100: the server's sender address or signing key came later, so only those two are still added. */
    private function completeEmail(HostingLink $link, OwnedDomain $domain): void
    {
        $mail = $link->site->mail;
        [$sender, $key] = [$mail !== null, $mail?->key !== null];
        if (($link->senderDone || !$sender) && ($link->keyDone || !$key)) {
            $this->links->later($link->serviceId, $this->in($link->told ? self::LATER_SECONDS : self::SOON_SECONDS));

            return;
        }
        $wanted = new HostingRecords($domain->name, $link->site, true);
        $plan = EmailSetupPlan::forHosting($domain, $this->zones->records($domain->id), $wanted, DomainDns::MAX_RECORDS, $this->clock->now());
        $missing = array_filter($plan->added, static fn (DnsRecord $r): bool => !(
            (!$link->senderDone && SpfRule::is($r)) || (!$link->keyDone && $wanted->key !== null && $r->sameRecord($wanted->key))
        ));
        if ($plan->refusal !== null || $plan->removed !== [] || $plan->changed !== null || $missing !== []) {
            // The customer has changed the domain since, so what is there stays as it is.
            [$sender, $key] = [true, true];
        } elseif (!$plan->upToDate() && !$this->add($link, $domain, $wanted, $plan)) {
            $this->links->later($link->serviceId, $this->in(self::SOON_SECONDS));

            return;
        }
        $this->links->connected($link->serviceId, $link->senderDone || $sender, $link->keyDone || $key, $this->clock->now(), $this->in(self::SOON_SECONDS));
    }

    /** Applies the plan as the button does: made again under the domain's lock, and refused when anything would be removed or has changed since. */
    private function add(HostingLink $link, OwnedDomain $domain, HostingRecords $wanted, EmailSetupPlan $plan): bool
    {
        $now = $this->clock->now();
        $edit = new EmailSetupEdit($domain->id, $link->accountId, self::ACTOR, $wanted, $plan->fingerprint(), false, $now);
        $result = $this->zones->applyEmailSetup($edit, DomainDns::MAX_RECORDS, DomainDns::LIMIT, DomainDns::WINDOW_SECONDS);
        if ($result->result !== DnsEditResult::APPLIED) {
            return false;
        }
        $this->audit->record(AuditEventType::DOMAIN_DNS_HOSTING_SET_UP, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $link->accountId, details: [
            'actor' => self::ACTOR,
            'domain' => $domain->id,
            'service' => $link->serviceId,
            'mail' => true,
            'added' => count($plan->added),
            'changed' => 0,
            'removed' => 0,
            'changes' => count($result->changeIds),
        ]);
        $this->readings->checkBy($link->accountId, $domain->name, $this->in(self::LOOK_AGAIN_SECONDS));

        return true;
    }

    /** Claimed before it is queued, so a fault can lose the email but never send two. */
    private function tell(HostingLink $link): void
    {
        if (!$this->links->tell($link->serviceId, $this->clock->now())) {
            return;
        }
        $owner = $this->owners->hosting($link->orderId, $link->lineNo);
        if ($owner === null || $owner['owner_email'] === null) {
            $this->logger->warning('hosting.domain_link_no_owner', ['service' => $link->serviceId]);

            return;
        }
        $this->outbox->enqueue(new EmailAddress($owner['owner_email']), EmailTemplates::HOSTING_CONNECTED, ['name' => $owner['owner_name'], 'domain' => $owner['domain']]);
    }

    /**
     * HO-100: any record that already sends visitors or email somewhere.
     *
     * @param list<ZoneRecord> $records
     */
    private static function customerWasFirst(array $records, HostingRecords $wanted): bool
    {
        foreach ($records as $z) {
            $r = $z->record;
            if (match ($r->name) {
                DnsRecord::APEX => in_array($r->type, [RecordType::A, RecordType::AAAA, RecordType::CNAME, RecordType::MX], true) || SpfRule::is($r),
                $wanted->www->name, '*' => in_array($r->type, [RecordType::A, RecordType::AAAA, RecordType::CNAME, RecordType::MX], true),
                HostedMail::KEY_NAME => true,
                default => false,
            }) {
                return true;
            }
        }

        return false;
    }

    private function in(int $seconds): \DateTimeImmutable
    {
        return $this->clock->now()->modify('+' . $seconds . ' seconds');
    }
}
