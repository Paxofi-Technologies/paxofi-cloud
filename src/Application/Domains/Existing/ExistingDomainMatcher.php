<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;

/**
 * Puts a domain in the account whose owner's confirmed email is the owner's
 * email at the registrar (THREAT-MODEL-EXISTING-DOMAINS.md ED-8, ED-9,
 * ED-20). With the switch off it only notes which domains would match, for
 * staff to see. Never by name, and never for a shared address.
 */
final class ExistingDomainMatcher implements ExistingDomainWork
{
    /** ED-9: an owner with more domains than this waits for staff. */
    public const int MOST_DOMAINS = 10;
    private const int EMAILS_PER_RUN = 200;
    private const int COMPARE_EVERY_SECONDS = 60;
    private const int RETRY_MINUTES = 60;

    private ?\DateTimeImmutable $compareAt = null;

    public function __construct(
        private readonly DomainMatchStore $store,
        private readonly SharedEmailStore $shared,
        private readonly ExistingDomainReads $reads,
        private readonly OwnerEmailHash $hash,
        private readonly SwitchReader $switches,
        private readonly EmailOutbox $outbox,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
    ) {
    }

    public function runOnce(): int
    {
        $now = $this->clock->now();
        if ($this->compareAt === null || $this->compareAt <= $now) {
            $compared = $this->store->compareNewEmails($this->hash, self::EMAILS_PER_RUN, $now);
            // A full batch means more are waiting; otherwise a new customer is seen within a minute.
            $this->compareAt = $compared === self::EMAILS_PER_RUN ? $now : $now->modify('+' . self::COMPARE_EVERY_SECONDS . ' seconds');
        }
        if (!$this->switches->isOn(OperatingSwitch::DomainMatching)) {
            return 0;
        }
        $registrars = $this->reads->openWithOwners();
        $entry = $this->store->due($registrars, $now);
        $shared = new SharedEmails(array_column($this->shared->all(), 'address'));
        // E-03: without the list, or before every owner was read, a shared address could not be told apart.
        if ($entry === null || $shared->isEmpty() || $this->store->ownersUnread($registrars, $this->hash->keyId, $now->modify('-1 day'))) {
            return 0;
        }
        $this->match($entry, $shared, $now);

        return 1;
    }

    /** @param array{id: string, registrar: string, name: string, expires_at: ?\DateTimeImmutable} $entry */
    private function match(array $entry, SharedEmails $shared, \DateTimeImmutable $now): void
    {
        $again = $now->modify('+' . self::RETRY_MINUTES . ' minutes');
        // ED-8: both read again now, not from our list.
        $reading = $this->reads->domain($entry['registrar'], $entry['name'], $entry['expires_at'] ?? $now->modify('+1 year'));
        if ($reading->outcome === DomainReading::UNKNOWN) {
            $this->store->lookAgain($entry['id'], $again);

            return;
        }
        try {
            $email = $reading->expiry === null || $reading->expiry <= $now ? null : $this->reads->owner($entry['registrar'], $entry['name']);
        } catch (RegistrarListFailed) {
            $this->store->lookAgain($entry['id'], $again);

            return;
        }
        $account = $email === null || $shared->covers($email) || $this->store->domainsOf($this->hash->of($email)) > self::MOST_DOMAINS
            ? null : $this->store->onlyAccountOf($email);
        if ($account === null) {
            $this->store->lookAgain($entry['id'], null);

            return;
        }
        $result = $this->store->link($entry['id'], $account, $reading->expiry, $this->reads->simulated($entry['registrar']), $now, function (AssignmentResult $done): void {
            // Both sides are the same address, so one email tells both (ED-12).
            $this->outbox->enqueue(new EmailAddress((string) $done->ownerEmail), EmailTemplates::DOMAIN_LINKED, ['name' => (string) $done->ownerName, 'domain' => (string) $done->domainName, 'to' => 'matched']);
        });
        if ($result->result !== AssignmentResult::DONE) {
            $this->store->lookAgain($entry['id'], null);

            return;
        }
        $this->audit->record(AuditEventType::EXISTING_DOMAIN_MATCHED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $account, details: [
            'domain' => (string) $result->domainId, 'registrar' => $entry['registrar'],
        ]);
    }
}
