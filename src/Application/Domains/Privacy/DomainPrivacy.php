<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Domain\Domains\RenewalWindow;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/**
 * A customer changes a registered domain's WHOIS privacy
 * (THREAT-MODEL-PROVISIONING.md §4.15, PV-113 to PV-117, PV-124): they list
 * their own account's domains and ask for a change; public needs their
 * consent again (PV-115). Nothing here calls a registrar: a request is
 * queued for the provider worker.
 */
final readonly class DomainPrivacy
{
    /** PV-117: customer requests per domain in WINDOW_SECONDS. */
    public const int CUSTOMER_LIMIT = 5;
    public const int WINDOW_SECONDS = 86400;
    public const int PAGE_SIZE = 50;
    private const string ID = '/^[a-f0-9]{32}$/D';

    public function __construct(private DomainPrivacyStore $store, private Clock $clock, private AuditTrail $audit)
    {
    }

    /**
     * PV-114: the session account's domains.
     *
     * @return list<OwnedDomain>
     */
    public function list(string $accountId, int $page): array
    {
        return $this->store->forAccount($accountId, self::PAGE_SIZE, max(0, $page - 1) * self::PAGE_SIZE);
    }

    /**
     * PV-114, PV-115, PV-117: a customer's request, for a domain of their account only.
     *
     * @param array<array-key, mixed> $input domain_id, privacy, consent
     * @throws DomainPrivacyRefused
     */
    public function request(string $identityId, string $accountId, ClientContext $client, array $input): OwnedDomain
    {
        $keys = array_keys($input);
        sort($keys);
        $domainId = $input['domain_id'] ?? null;
        $privacy = is_string($input['privacy'] ?? null) ? WhoisPrivacy::tryFrom($input['privacy']) : null;
        $consent = $input['consent'] ?? null;
        if ($keys !== ['consent', 'domain_id', 'privacy'] || !is_string($domainId) || preg_match(self::ID, $domainId) !== 1
            || $privacy === null || !is_bool($consent)) {
            throw new DomainPrivacyRefused(DomainPrivacyRefused::INVALID);
        }
        $actor = ['actor' => $identityId, 'by' => NewPrivacyChange::CUSTOMER, 'domain' => $domainId];
        // PV-115: public is only ever queued with the customer's consent stored.
        if ($privacy === WhoisPrivacy::Public && !$consent) {
            throw $this->refused($client, $accountId, $actor, DomainPrivacyRefused::CONSENT_REQUIRED);
        }
        $now = $this->clock->now();
        // PV-228: after grace the domain may be leaving the registry; nothing is changed at the registrar.
        $domain = $this->store->find($accountId, $domainId);
        if ($domain !== null && $now >= RenewalWindow::graceEnds($domain->expiresAt, $domain->graceDays)) {
            throw $this->refused($client, $accountId, $actor, DomainPrivacyRefused::UNAVAILABLE);
        }
        $consentAt = $privacy === WhoisPrivacy::Public ? $now : null;
        $result = $this->store->add(
            new NewPrivacyChange($domainId, $accountId, $privacy, NewPrivacyChange::CUSTOMER, $identityId, null, $consentAt, $now),
            self::CUSTOMER_LIMIT,
            self::WINDOW_SECONDS,
        );

        return $this->added($result, $client, $accountId, $actor, $privacy, $consentAt);
    }

    /**
     * @param array<string, string> $actor
     * @throws DomainPrivacyRefused
     */
    private function added(PrivacyRequestResult $result, ClientContext $client, ?string $accountId, array $actor, WhoisPrivacy $privacy, ?\DateTimeImmutable $consentAt): OwnedDomain
    {
        if ($result->result !== PrivacyRequestResult::ADDED || $result->changeId === null) {
            throw $this->refused($client, $result->accountId ?? $accountId, $actor, $result->result, $result->retryAfter);
        }
        $details = $actor + ['change' => $result->changeId, 'privacy' => $privacy->value];
        if ($consentAt !== null) {
            // Audit details are short codes, so the time is a Unix timestamp.
            $details['consent_at'] = $consentAt->getTimestamp();
        }
        $this->audit->record(AuditEventType::DOMAIN_PRIVACY_CHANGE_REQUESTED, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: $details);
        $domainId = $actor['domain'] ?? '';

        return $this->store->find($result->accountId, $domainId) ?? throw new DomainPrivacyRefused(DomainPrivacyRefused::NOT_FOUND);
    }

    /** @param array<string, string> $actor */
    private function refused(ClientContext $client, ?string $accountId, array $actor, string $reason, int $retryAfter = 0): DomainPrivacyRefused
    {
        $this->audit->record(AuditEventType::DOMAIN_PRIVACY_CHANGE_REFUSED, AuditEvent::FAILURE, $client, accountId: $accountId, details: $actor + ['reason' => $reason]);

        return new DomainPrivacyRefused($reason, $retryAfter);
    }
}
