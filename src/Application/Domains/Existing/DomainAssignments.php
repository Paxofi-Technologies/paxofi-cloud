<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Staff give a domain we already hold to the customer it belongs to, or take
 * it out again (THREAT-MODEL-EXISTING-DOMAINS.md ED-11, ED-12, ED-18, ED-22).
 * One member proposes it with the proof seen, another approves, each with a
 * fresh code. Nothing here calls a registrar: a link waits for the provider
 * worker, which reads the domain there first.
 */
final readonly class DomainAssignments
{
    /** Like the hosting changes (HO-26): working through a list of domains takes more than the usual 5. */
    public const int CODE_ATTEMPTS = 10;
    private const int CODE_WINDOW = 900;
    public const int CHECKS_PER_HOUR = 60;
    public const int SEARCHES_PER_HOUR = 120;
    public const int PROOF_MAX = 500;
    private const int CUSTOMERS_SHOWN = 20;
    private const string ID = '/^[a-f0-9]{32}$/D';

    /** @param \Closure(string, string, ClientContext): bool $verifyCode staff ID, code, client */
    public function __construct(
        private StaffAuthorizer $authorizer,
        private DomainAssignmentStore $store,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private EmailOutbox $outbox,
        private AuditTrail $audit,
        private Clock $clock,
        private SharedEmailStore $shared,
    ) {
    }

    /**
     * Finds the customer by the owner's email, a name or the account id.
     *
     * @param array<array-key, mixed> $input search
     * @return list<array{account_id: string, account_name: string, owner_name: string, owner_email: string, ready: bool}>
     * @throws ExistingDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function customers(string $staffId, ClientContext $client, array $input): array
    {
        $this->authorizer->authorize($staffId, Permission::DomainsLink, $client);
        $text = is_string($input['search'] ?? null) ? trim($input['search']) : '';
        if (array_keys($input) !== ['search'] || preg_match('/^[^\p{Cc}]{3,100}$/Du', $text) !== 1) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        $this->limit('existing-domains:customers:' . $staffId, self::SEARCHES_PER_HOUR, 3600);
        $found = $this->store->customers($text, self::CUSTOMERS_SHOWN);
        // ED-21: how many, never what was typed.
        $this->audit->record(AuditEventType::EXISTING_DOMAIN_CUSTOMER_SEARCHED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'found' => count($found)]);

        return $found;
    }

    /**
     * ED-18, ED-22: the worker reads this domain at that registrar, whichever of the five it is.
     *
     * @param array<array-key, mixed> $input registrar, name
     * @throws ExistingDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function check(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::ProvisioningJobManage, $client);
        $registrar = $input['registrar'] ?? null;
        $name = is_string($input['name'] ?? null) ? strtolower(trim($input['name'])) : '';
        if (count($input) !== 2 || !is_string($registrar) || !isset(ExistingDomainsAdmin::REGISTRARS[$registrar]) || !RegistrarDomain::isName($name)) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        $this->limit('existing-domains:check:' . $staffId, self::CHECKS_PER_HOUR, 3600);
        if (!$this->store->requestCheck($registrar, $name, $staffId, $this->clock->now())) {
            throw new ExistingDomainRefused(ExistingDomainRefused::ALREADY_HERE);
        }
        $this->audit->record(AuditEventType::EXISTING_DOMAIN_CHECK_REQUESTED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'registrar' => $registrar]);
    }

    /**
     * @param array<array-key, mixed> $input domain_id, account_id, proof, code
     * @throws ExistingDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function assign(string $staffId, ClientContext $client, array $input): void
    {
        $this->propose(DomainAssignmentStore::LINK, $staffId, $client, $input, ['account_id', 'code', 'domain_id', 'proof']);
    }

    /**
     * @param array<array-key, mixed> $input domain_id, proof, code
     * @throws ExistingDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function unassign(string $staffId, ClientContext $client, array $input): void
    {
        $this->propose(DomainAssignmentStore::UNLINK, $staffId, $client, $input, ['code', 'domain_id', 'proof']);
    }

    /**
     * @param array<array-key, mixed> $input id, approve, code
     * @throws ExistingDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function decide(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::DomainsLink, $client);
        $approve = $input['approve'] ?? null;
        $id = self::shape($input, ['approve', 'code', 'id'], 'id');
        if (!is_bool($approve)) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        $details = ['actor' => $staffId, 'proposal' => $id];
        $this->stepUp($staffId, $input['code'], $client, $details);
        $result = $this->store->decide($id, $approve, $staffId, $this->clock->now(), function (AssignmentResult $done): void {
            if ($done->ownerEmail !== null && $done->domainName !== null) {
                $this->outbox->enqueue(new EmailAddress($done->ownerEmail), EmailTemplates::DOMAIN_LINKED, ['name' => (string) $done->ownerName, 'domain' => $done->domainName, 'to' => 'removed']);
            }
        });
        if ($result->result !== AssignmentResult::DONE) {
            throw $this->refused($client, $result->accountId, $details, $result->result);
        }
        $details['kind'] = (string) $result->kind;
        $this->audit->record($approve ? AuditEventType::EXISTING_DOMAIN_APPROVED : AuditEventType::EXISTING_DOMAIN_DECLINED, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: $details);
        if ($approve && $result->kind === DomainAssignmentStore::UNLINK) {
            $this->audit->record(AuditEventType::EXISTING_DOMAIN_UNLINKED, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: ['proposal' => $id, 'domain' => (string) $result->domainId]);
        }
    }

    /**
     * ED-9: adds or removes an address that proves nothing.
     *
     * @param array<array-key, mixed> $input address, shared, code
     * @throws ExistingDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function sharedEmail(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::DomainsLink, $client);
        $keys = array_keys($input);
        sort($keys);
        $address = is_string($input['address'] ?? null) ? SharedEmails::entry($input['address']) : null;
        $shared = $input['shared'] ?? null;
        if ($keys !== ['address', 'code', 'shared'] || $address === null || !is_bool($shared)) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        // ED-21: which kind of entry, never the address.
        $details = ['actor' => $staffId, 'change' => $shared ? 'added' : 'removed', 'entry' => $address[0] === '@' ? 'domain' : 'address'];
        $this->stepUp($staffId, $input['code'], $client, $details);
        if (!($shared ? $this->shared->add($address, $staffId, $this->clock->now()) : $this->shared->remove($address))) {
            throw new ExistingDomainRefused($shared ? ExistingDomainRefused::ALREADY_SHARED : ExistingDomainRefused::NOT_FOUND);
        }
        $this->audit->record(AuditEventType::EXISTING_DOMAIN_SHARED_EMAILS_CHANGED, AuditEvent::SUCCESS, $client, details: $details);
    }

    /**
     * @param DomainAssignmentStore::* $kind
     * @param array<array-key, mixed> $input
     * @param list<string> $expected
     */
    private function propose(string $kind, string $staffId, ClientContext $client, array $input, array $expected): void
    {
        $this->authorizer->authorize($staffId, Permission::DomainsLink, $client);
        $entryId = self::shape($input, $expected, 'domain_id');
        $accountId = $kind === DomainAssignmentStore::LINK ? self::shape($input, $expected, 'account_id') : null;
        $proof = is_string($input['proof']) ? trim($input['proof']) : '';
        if (preg_match('/^[^\p{Cc}]{10,' . self::PROOF_MAX . '}$/Du', $proof) !== 1) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        $details = ['actor' => $staffId, 'kind' => $kind, 'entry' => $entryId];
        $this->stepUp($staffId, $input['code'], $client, $details);
        $result = $this->store->propose($kind, $entryId, $accountId, $proof, $staffId, $this->clock->now());
        if ($result->result !== AssignmentResult::DONE) {
            throw $this->refused($client, null, $details, $result->result);
        }
        $this->audit->record(AuditEventType::EXISTING_DOMAIN_PROPOSED, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: $details + ['proposal' => (string) $result->proposalId]);
    }

    /**
     * @param array<array-key, mixed> $input
     * @param list<string> $expected the sorted keys
     */
    private static function shape(array $input, array $expected, string $idKey): string
    {
        $keys = array_keys($input);
        sort($keys);
        $id = $input[$idKey] ?? null;
        if ($keys !== $expected || !is_string($id) || preg_match(self::ID, $id) !== 1) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }

        return $id;
    }

    /** @param array<string, string> $details */
    private function stepUp(string $staffId, mixed $code, ClientContext $client, array $details): void
    {
        $this->limit('existing-domains:code:' . $staffId, self::CODE_ATTEMPTS, self::CODE_WINDOW);
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($client, null, $details, ExistingDomainRefused::STEP_UP);
        }
    }

    private function limit(string $key, int $limit, int $window): void
    {
        $retry = $this->limiter->hit($key, $limit, $window);
        if ($retry > 0) {
            throw new ExistingDomainRefused(ExistingDomainRefused::THROTTLED, $retry);
        }
    }

    /**
     * @param array<string, string> $details
     * @param ExistingDomainRefused::* $reason
     */
    private function refused(ClientContext $client, ?string $accountId, array $details, string $reason): ExistingDomainRefused
    {
        $this->audit->record(AuditEventType::EXISTING_DOMAIN_CHANGE_REFUSED, AuditEvent::FAILURE, $client, accountId: $accountId, details: $details + ['reason' => $reason]);

        return new ExistingDomainRefused($reason);
    }
}
