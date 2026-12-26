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
use Paxofi\Core\Contracts\PasswordHasher;

/**
 * The provider worker's side of a claim (THREAT-MODEL-EXISTING-DOMAINS.md
 * ED-10): sends the code to the owner's email at the registrar, and after the
 * right code puts the domain in the account. Why a claim went nowhere is kept
 * for staff and never shown to the customer (E-04).
 */
final class ExistingDomainClaimWorker implements ExistingDomainWork
{
    public const int CODES_PER_DAY = 3;
    private const int ATTEMPTS = 6;
    private const int KEEP_DAYS = 30;

    private ?\DateTimeImmutable $forgetAt = null;

    public function __construct(
        private readonly DomainClaimStore $store,
        private readonly SharedEmailStore $shared,
        private readonly ExistingDomainReads $reads,
        private readonly OwnerEmailHash $hash,
        private readonly PasswordHasher $hasher,
        private readonly EmailOutbox $outbox,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
    ) {
    }

    public function runOnce(): int
    {
        $now = $this->clock->now();
        if ($this->forgetAt === null || $this->forgetAt <= $now) {
            $this->store->forget($now->modify('-' . self::KEEP_DAYS . ' days'));
            $this->forgetAt = $now->modify('+1 hour');
        }
        $claim = $this->store->due(array_values(array_diff(array_keys(ExistingDomainsAdmin::REGISTRARS), $this->reads->open())), $now);
        if ($claim === null) {
            return 0;
        }
        if ($claim->entryId === null || $claim->registrar === null || !$this->reads->givesOwners($claim->registrar)) {
            $this->store->notDone($claim, 'not_available', null, $now);

            return 1;
        }
        if (!$claim->confirmed && $this->store->codesSent($claim->entryId, $now->modify('-1 day')) >= self::CODES_PER_DAY) {
            $this->store->notDone($claim, 'too_many_codes', null, $now);

            return 1;
        }
        try {
            $email = $this->reads->owner($claim->registrar, $claim->name);
        } catch (RegistrarListFailed $e) {
            $this->again($claim, $e->reason, $now);

            return 1;
        }
        if ($email === null || (new SharedEmails(array_column($this->shared->all(), 'address')))->covers($email)) {
            $this->store->notDone($claim, 'owner_email_unusable', null, $now);
        } elseif ($claim->confirmed) {
            $this->link($claim, $claim->registrar, $email, $now);
        } else {
            $this->send($claim, $claim->registrar, $email, $now);
        }

        return 1;
    }

    private function send(DomainClaim $claim, string $registrar, string $email, \DateTimeImmutable $now): void
    {
        // A test site's owners are made up, so there the code goes to the customer who asked. Never in production.
        $to = $this->reads->simulated($registrar) ? $this->store->ownerEmail($claim->accountId) : $email;
        if ($to === null) {
            $this->store->notDone($claim, 'owner_email_unusable', null, $now);

            return;
        }
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $this->store->codeSent($claim, $this->hash->of($email), $this->hasher->hash($claim->id . $code), $now, function () use ($to, $claim, $code): void {
            $this->outbox->enqueue(new EmailAddress($to), EmailTemplates::DOMAIN_CLAIM_CODE, ['name' => '', 'domain' => $claim->name, 'code' => $code]);
        });
        $this->audit->record(AuditEventType::EXISTING_DOMAIN_CLAIM_CODE_SENT, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $claim->accountId, details: ['claim' => $claim->id, 'registrar' => $registrar]);
    }

    private function link(DomainClaim $claim, string $registrar, string $email, \DateTimeImmutable $now): void
    {
        // The code proved the owner's email of a moment ago; another owner now is another person.
        if ($claim->ownerHash === null || !hash_equals($claim->ownerHash, $this->hash->of($email))) {
            $this->store->notDone($claim, ExistingDomainLinker::OWNER_CHANGED, null, $now);

            return;
        }
        $reading = $this->reads->domain($registrar, $claim->name, $claim->expiresAt ?? $now->modify('+1 year'));
        if ($reading->outcome === DomainReading::UNKNOWN) {
            $this->again($claim, $reading->storedCode(), $now);

            return;
        }
        if ($reading->expiry === null || $reading->expiry <= $now) {
            $this->store->notDone($claim, $reading->expiry === null ? DomainReading::NOT_AT_REGISTRAR : ExistingDomainLinker::EXPIRED, null, $now);

            return;
        }
        $simulated = $this->reads->simulated($registrar);
        $result = $this->store->link($claim, $reading->expiry, $simulated, $now, function (AssignmentResult $done) use ($email, $simulated): void {
            $common = ['domain' => (string) $done->domainName];
            $this->outbox->enqueue(new EmailAddress((string) $done->ownerEmail), EmailTemplates::DOMAIN_LINKED, ['name' => (string) $done->ownerName, 'to' => 'claimed'] + $common);
            // ED-12: the old address hears of it too, unless it is the same one or made up.
            if (!$simulated && strcasecmp($email, (string) $done->ownerEmail) !== 0) {
                $this->outbox->enqueue(new EmailAddress($email), EmailTemplates::DOMAIN_LINKED, ['name' => '', 'to' => 'claimed_registrant'] + $common);
            }
        });
        if ($result->result !== AssignmentResult::DONE) {
            $this->store->notDone($claim, $result->result, null, $now);

            return;
        }
        $this->audit->record(AuditEventType::EXISTING_DOMAIN_CLAIMED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $claim->accountId, details: [
            'claim' => $claim->id, 'domain' => (string) $result->domainId, 'registrar' => $registrar,
        ]);
    }

    /** Someone is waiting at the screen, so sooner than for staff. */
    private function again(DomainClaim $claim, string $code, \DateTimeImmutable $now): void
    {
        $this->store->notDone($claim, $code, $claim->attempts + 1 >= self::ATTEMPTS ? null : $now->modify('+2 minutes'), $now);
    }
}
