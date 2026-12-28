<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\AccountOwners;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RecentEmailChanges;
use PaxofiCloud\Application\Contracts\RecentRecoveries;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Identity\SignIn\SignInAlerts;

/**
 * A customer asks for a domain's name servers to change
 * (THREAT-MODEL-PROVISIONING.md §4.21, PV-165 to PV-169, PV-174, PV-175).
 * The caller has already checked the session, the `domains.manage`
 * permission and a fresh step-up (PV-166). Nothing here calls a registrar:
 * the request is queued for the provider worker.
 */
final readonly class DomainNameServers
{
    /** PV-169: requests per domain in WINDOW_SECONDS. */
    public const int LIMIT = 5;
    public const int WINDOW_SECONDS = 86400;
    public const string SECURITY_CHANGE = 'domain_nameservers_changed';
    private const string ID = '/^[a-f0-9]{32}$/D';

    public function __construct(
        private DomainNameServerStore $store,
        private DomainPrivacyStore $domains,
        private Clock $clock,
        private AuditTrail $audit,
        private ?SignInAlerts $alerts = null,
        private ?RecentEmailChanges $emailChanges = null,
        private ?RecentRecoveries $recoveries = null,
        private ?AccountOwners $owners = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input domain_id, nameservers (the step-up fields already removed)
     * @throws DomainNameServersRefused
     */
    public function request(string $identityId, string $accountId, ClientContext $client, array $input): OwnedDomain
    {
        $keys = array_keys($input);
        sort($keys);
        $domainId = $input['domain_id'] ?? null;
        if ($keys !== ['domain_id', 'nameservers'] || !is_string($domainId) || preg_match(self::ID, $domainId) !== 1) {
            throw new DomainNameServersRefused(DomainNameServersRefused::MALFORMED);
        }
        $actor = ['actor' => $identityId, 'domain' => $domainId];
        // PV-165: the account's own domain only; another account's is the same as an unknown id.
        $domain = $this->domains->find($accountId, $domainId);
        if ($domain === null) {
            throw $this->refused($client, $accountId, $actor, DomainNameServersRefused::NOT_FOUND);
        }
        // PV-345: name servers decide where the website and email go, so they wait out
        // an owner address change (T-70) and a support-led two-step recovery (T-81).
        $now = $this->clock->now();
        if ($this->emailChanges?->ownerAddressRecentlyChanged($accountId, $now) === true) {
            throw $this->refused($client, $accountId, $actor, DomainNameServersRefused::RECENT_EMAIL_CHANGE);
        }
        if ($this->recoveries?->ownerRecentlyRecovered($accountId, $now) === true) {
            throw $this->refused($client, $accountId, $actor, DomainNameServersRefused::RECENT_RECOVERY);
        }
        try {
            $hosts = NameServerHosts::parse($input['nameservers'], $domain->name);
        } catch (DomainNameServersRefused $e) {
            throw $this->refused($client, $accountId, $actor, $e->reason);
        }
        $result = $this->store->add(new NewNameServerChange($domainId, $accountId, $hosts, $identityId, $this->clock->now()), self::LIMIT, self::WINDOW_SECONDS);
        if ($result->result !== NameServerRequestResult::ADDED || $result->changeId === null) {
            throw $this->refused($client, $accountId, $actor, $result->result, $result->retryAfter);
        }
        $this->audit->record(AuditEventType::DOMAIN_NAMESERVERS_CHANGE_REQUESTED, AuditEvent::SUCCESS, $client, $identityId, $accountId, $actor + [
            'change' => $result->changeId,
            'hosts' => count($hosts),
        ]);
        // PV-174, PV-387: the member who asked and the account owner are told, naming no domain or host.
        $this->alerts?->securityChanged($identityId, $client, self::SECURITY_CHANGE);
        $owner = $this->owners?->ownerOf($accountId);
        if ($owner !== null && $owner->identityId !== $identityId) {
            $this->alerts?->securityChanged($owner->identityId, $client, self::SECURITY_CHANGE);
        }

        return $this->domains->find($accountId, $domainId) ?? throw new DomainNameServersRefused(DomainNameServersRefused::NOT_FOUND);
    }

    /** @param array<string, string> $actor */
    private function refused(ClientContext $client, string $accountId, array $actor, string $reason, int $retryAfter = 0): DomainNameServersRefused
    {
        $this->audit->record(AuditEventType::DOMAIN_NAMESERVERS_CHANGE_REFUSED, AuditEvent::FAILURE, $client, $actor['actor'] ?? null, $accountId, $actor + ['reason' => $reason]);

        return new DomainNameServersRefused($reason, $retryAfter);
    }
}
