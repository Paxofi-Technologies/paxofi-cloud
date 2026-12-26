<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Domains\Sync\DomainReader;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;

/**
 * The provider worker's side of adding and assigning (THREAT-MODEL-EXISTING-DOMAINS.md
 * ED-11, ED-12, ED-18, ED-22): it reads one domain a staff member named, or
 * reads an approved one again and puts it in the customer's account. Every
 * registrar can read one domain, so this works for all of them. Reads only.
 */
final readonly class ExistingDomainLinker
{
    public const int ATTEMPTS = 6;
    private const int RETRY_MINUTES = 10;
    public const string EXPIRED = 'domain_expired';
    public const string OWNER_CHANGED = 'owner_changed';

    /** @var array<string, DomainReader> */
    private array $readers;
    /** @var array<string, RegistrarDomainLister> registrars whose owner email can be read */
    private array $listers;

    /**
     * @param list<DomainReader> $readers
     * @param list<RegistrarDomainLister> $listers
     */
    public function __construct(
        private DomainAssignmentStore $store,
        array $readers,
        array $listers,
        private ProviderCircuit $circuit,
        private EmailOutbox $outbox,
        private AuditTrail $audit,
        private Clock $clock,
        string $appEnv,
        private ?Logger $logger = null,
    ) {
        $byProvider = [];
        foreach ($readers as $reader) {
            // ED-5: a test site never puts a real customer's domain in an account, nor production a made-up one.
            if ($reader->simulated() !== ($appEnv === 'production')) {
                $byProvider[$reader->provider()] = $reader;
            }
        }
        $this->readers = $byProvider;
        $this->listers = array_combine(array_map(static fn (RegistrarDomainLister $l): string => $l->provider(), $listers), $listers);
    }

    /** @return int 1 when a domain was read */
    public function runOnce(): int
    {
        $open = array_values(array_filter(array_keys($this->readers), fn (string $registrar): bool => $this->circuit->wait($registrar) === 0));
        $now = $this->clock->now();
        $link = $this->store->dueLink($open, $now);
        if ($link !== null) {
            $this->link($link, $now);

            return 1;
        }
        $check = $this->store->dueCheck($open);
        if ($check === null) {
            return 0;
        }
        // The simulator answers with this date; a real registrar with its own.
        $reading = $this->read($check['registrar'], $check['name'], $now->modify('+200 days'));
        $this->store->saveCheck($check['registrar'], $check['name'], $reading->storedCode(), $reading->expiry, $now);

        return 1;
    }

    private function link(ApprovedLink $link, \DateTimeImmutable $now): void
    {
        $reading = $this->read($link->registrar, $link->name, $link->expiresAt);
        if ($reading->outcome === DomainReading::UNKNOWN) {
            $this->tryAgain($link, $reading->storedCode(), $now);

            return;
        }
        if ($reading->expiry === null) {
            $this->fail($link, DomainReading::NOT_AT_REGISTRAR, $now);

            return;
        }
        if ($reading->expiry <= $now) {
            $this->fail($link, self::EXPIRED, $now);

            return;
        }
        $lister = $this->listers[$link->registrar] ?? null;
        $registrant = null;
        if ($lister !== null) {
            try {
                $registrant = $lister->ownerEmail($link->name);
            } catch (RegistrarListFailed $e) {
                $this->tryAgain($link, $e->reason, $now);

                return;
            }
            // The staff approved what they saw; another owner now needs another look.
            if ($link->ownerHint !== null && OwnerHint::of($registrant) !== $link->ownerHint) {
                $this->fail($link, self::OWNER_CHANGED, $now);

                return;
            }
        }
        $simulated = $this->readers[$link->registrar]->simulated();
        $registrant = $simulated || OwnerHint::of($registrant) === null ? null : $registrant;
        $result = $this->store->link($link, $reading->expiry, $simulated, $now, function (AssignmentResult $done) use ($registrant, $now): void {
            $this->tell($done, $registrant, $now);
        });
        if ($result->result !== AssignmentResult::DONE) {
            $this->fail($link, $result->result, $now);

            return;
        }
        $this->audit->record(AuditEventType::EXISTING_DOMAIN_LINKED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $link->accountId, details: [
            'proposal' => $link->id, 'domain' => (string) $result->domainId, 'registrar' => $link->registrar, 'registrant_told' => $registrant !== null,
        ]);
    }

    /** ED-12: both sides, in the transaction that creates the domain; one email when they are the same address. */
    private function tell(AssignmentResult $done, ?string $registrant, \DateTimeImmutable $now): void
    {
        $common = ['domain' => (string) $done->domainName, 'held_until' => StaffLink::heldUntil($now)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
        $this->outbox->enqueue(new EmailAddress((string) $done->ownerEmail), EmailTemplates::DOMAIN_LINKED, ['name' => (string) $done->ownerName, 'to' => 'account'] + $common);
        if ($registrant !== null && strcasecmp($registrant, (string) $done->ownerEmail) !== 0) {
            $this->outbox->enqueue(new EmailAddress($registrant), EmailTemplates::DOMAIN_LINKED, ['name' => '', 'to' => 'registrant'] + $common);
        }
    }

    private function read(string $registrar, string $name, \DateTimeImmutable $expiry): DomainReading
    {
        try {
            return $this->readers[$registrar]->readDomain($name, $expiry);
        } catch (\Throwable $e) {
            $this->logger?->error('domains.existing_read_failed', ['registrar' => $registrar, 'exception' => $e::class]);

            return DomainReading::unknown(DomainReading::REGISTRAR_ERROR);
        }
    }

    private function tryAgain(ApprovedLink $link, string $code, \DateTimeImmutable $now): void
    {
        if ($link->attempts + 1 >= self::ATTEMPTS) {
            $this->fail($link, $code, $now);

            return;
        }
        $this->store->linkNotDone($link, $code, $now->modify('+' . self::RETRY_MINUTES . ' minutes'), $now);
    }

    private function fail(ApprovedLink $link, string $code, \DateTimeImmutable $now): void
    {
        $this->store->linkNotDone($link, $code, null, $now);
        $this->audit->record(AuditEventType::EXISTING_DOMAIN_LINK_FAILED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $link->accountId, details: ['proposal' => $link->id, 'registrar' => $link->registrar, 'reason' => $code]);
    }
}
