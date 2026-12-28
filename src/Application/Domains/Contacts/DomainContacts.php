<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\AccountOwners;
use PaxofiCloud\Application\Contracts\AccountRoles;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RecentEmailChanges;
use PaxofiCloud\Application\Contracts\RecentRecoveries;
use PaxofiCloud\Application\Domains\Existing\StaffLink;
use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Identity\SignIn\SignInAlerts;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Domain\Identity\CustomerRole;

/**
 * A customer reads or changes a domain's registrant contact
 * (THREAT-MODEL-PROVISIONING.md §4.38, PV-322 to PV-329). The caller has
 * already checked the session, the route permission and, for a change, a
 * fresh step-up (PV-323). Nothing here calls a registrar: the change is
 * queued for the provider worker (PV-325). The contact is never audited,
 * logged or put in the job row: those carry the domain and a fixed code (PV-327).
 */
final readonly class DomainContacts
{
    /** PV-328, PV-333: production registrars whose contact call is confirmed. A code list, not a setting. */
    public const array PRODUCTION_CONTACTS = [];
    /** Requests per domain in WINDOW_SECONDS. */
    public const int LIMIT = 3;
    public const int WINDOW_SECONDS = 86400;
    public const string SECURITY_CHANGE = 'domain_contact_changed';
    /** PV-322: who may change a contact. */
    public const array ROLES = [CustomerRole::Owner, CustomerRole::Admin];
    private const string ID = '/^[a-f0-9]{32}$/D';

    /** @param list<string> $available "registrar:simulated|real" keys with a confirmed call here (PV-328) */
    public function __construct(
        private DomainContactStore $store,
        private AccountRoles $roles,
        private Clock $clock,
        private AuditTrail $audit,
        private array $available,
        private ?SignInAlerts $alerts = null,
        private ?RecentEmailChanges $emailChanges = null,
        private ?RecentRecoveries $recoveries = null,
        private ?AccountOwners $owners = null,
        private ?RegistrantNotices $registrants = null,
    ) {
    }

    public static function key(string $registrar, bool $simulated): string
    {
        return $registrar . ':' . ($simulated ? 'simulated' : 'real');
    }

    /**
     * PV-328, PV-333: on staging every registrar is the simulator; production only the confirmed calls.
     *
     * @return list<string>
     */
    public static function availableIn(string $appEnv): array
    {
        $keys = [];
        foreach ($appEnv === 'production' ? self::PRODUCTION_CONTACTS : RegistrarChoice::REGISTERS as $registrar) {
            $keys[] = self::key($registrar, $appEnv !== 'production');
        }

        return $keys;
    }

    /** PV-329: .ng names go through support. */
    public static function isNg(string $domain): bool
    {
        return str_ends_with(strtolower($domain), '.ng');
    }

    /** The account's own domain, or null (PV-327). */
    public function view(string $identityId, string $accountId, string $domainId): ?DomainContactPage
    {
        if (preg_match(self::ID, $domainId) !== 1) {
            return null;
        }
        $state = $this->store->state($accountId, $domainId);

        return $state === null ? null : $this->page($state, $this->mayChange($accountId, $identityId));
    }

    /**
     * @param array<array-key, mixed> $input domain_id, contact, contact_consent (the step-up fields already removed)
     * @throws DomainContactsRefused
     */
    public function request(string $identityId, string $accountId, ClientContext $client, array $input): DomainContactPage
    {
        $consent = $input['contact_consent'] ?? false;
        $keys = array_keys(array_diff_key($input, ['contact_consent' => true]));
        sort($keys);
        $domainId = $input['domain_id'] ?? null;
        $fields = $input['contact'] ?? null;
        if ($keys !== ['contact', 'domain_id'] || !is_string($domainId) || preg_match(self::ID, $domainId) !== 1 || !is_array($fields) || !is_bool($consent)) {
            throw new DomainContactsRefused(DomainContactsRefused::MALFORMED);
        }
        $actor = ['actor' => $identityId, 'domain' => $domainId];
        if (!$this->mayChange($accountId, $identityId)) {
            throw $this->refused($client, $accountId, $actor, DomainContactsRefused::NOT_ALLOWED);
        }
        // PV-323, T-70: a change of registrant is a way to take a domain; wait out an owner address change.
        if ($this->emailChanges?->ownerAddressRecentlyChanged($accountId, $this->clock->now()) === true) {
            throw $this->refused($client, $accountId, $actor, DomainContactsRefused::RECENT_EMAIL_CHANGE);
        }
        // PV-345, T-81: and a support-led two-step recovery.
        if ($this->recoveries?->ownerRecentlyRecovered($accountId, $this->clock->now()) === true) {
            throw $this->refused($client, $accountId, $actor, DomainContactsRefused::RECENT_RECOVERY);
        }
        if (!$consent) {
            throw $this->refused($client, $accountId, $actor, DomainContactsRefused::CONTACT_CONSENT_REQUIRED);
        }
        $state = $this->store->state($accountId, $domainId);
        if ($state === null) {
            throw $this->refused($client, $accountId, $actor, DomainContactsRefused::NOT_FOUND);
        }
        if ($this->unavailable($state) === DomainContactsRefused::CONTACT_SUPPORT) {
            throw $this->refused($client, $accountId, $actor, DomainContactsRefused::CONTACT_SUPPORT);
        }
        try {
            $contact = DomainContact::fromInput($fields);
        } catch (InvalidDomainContact $e) {
            // Field names only, never what was typed.
            throw $this->refused($client, $accountId, $actor, DomainContactsRefused::INVALID, errors: $e->errors);
        }
        // PV-324: what a registrar would refuse is refused here, before anything is sent.
        if (Registrant::fromContact($contact) === null) {
            throw $this->refused($client, $accountId, $actor, DomainContactsRefused::INVALID, errors: ['phone' => 'Use the international format, e.g. +2348012345678.']);
        }
        $result = $this->store->add(new NewContactChange($domainId, $accountId, $contact, $identityId, $this->clock->now(), $this->available), self::LIMIT, self::WINDOW_SECONDS);
        if ($result->result !== ContactChangeRequestResult::ADDED || $result->changeId === null) {
            throw $this->refused($client, $accountId, $actor, $result->result, $result->retryAfter);
        }
        $this->audit->record(AuditEventType::DOMAIN_CONTACT_CHANGE_REQUESTED, AuditEvent::SUCCESS, $client, $identityId, $accountId, $actor + [
            'change' => $result->changeId,
            'email_changed' => $result->emailChanged,
            'contact_consent' => true,
        ]);
        // The member who asked and the account owner are told, naming no domain and no contact (PV-387).
        $this->alerts?->securityChanged($identityId, $client, self::SECURITY_CHANGE);
        $owner = $this->owners?->ownerOf($accountId);
        if ($owner !== null && $owner->identityId !== $identityId) {
            $this->alerts?->securityChanged($owner->identityId, $client, self::SECURITY_CHANGE);
        }
        // PV-388: and the domain's contact before and after.
        $this->registrants?->changeRequested($state->name, $state->contact?->email, $contact->email, $owner?->email);

        $after = $this->store->state($accountId, $domainId) ?? throw new DomainContactsRefused(DomainContactsRefused::NOT_FOUND);

        return $this->page($after, true);
    }

    private function mayChange(string $accountId, string $identityId): bool
    {
        return in_array($this->roles->roleOf($accountId, $identityId), self::ROLES, true);
    }

    /** Null when a change is offered for this domain now. */
    private function unavailable(DomainContactState $state): ?string
    {
        if ($state->onHold) {
            return DomainContactsRefused::SUSPENDED;
        }
        if (self::isNg($state->name) || !in_array(self::key($state->registrar, $state->simulated), $this->available, true)) {
            return DomainContactsRefused::CONTACT_SUPPORT;
        }
        if (StaffLink::holds($state->staffLinkedAt, $this->clock->now())) {
            return DomainContactsRefused::RECENTLY_LINKED;
        }

        return null;
    }

    private function page(DomainContactState $state, bool $mayChange): DomainContactPage
    {
        return new DomainContactPage($state, $this->unavailable($state), $mayChange);
    }

    /**
     * @param array<string, string> $actor
     * @param array<string, string> $errors
     */
    private function refused(ClientContext $client, string $accountId, array $actor, string $reason, int $retryAfter = 0, array $errors = []): DomainContactsRefused
    {
        $this->audit->record(AuditEventType::DOMAIN_CONTACT_CHANGE_REFUSED, AuditEvent::FAILURE, $client, $actor['actor'] ?? null, $accountId, $actor + ['reason' => $reason]);

        return new DomainContactsRefused($reason, $retryAfter, $errors);
    }
}
