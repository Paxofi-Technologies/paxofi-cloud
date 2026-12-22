<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RecentEmailChanges;
use PaxofiCloud\Application\Contracts\RecentRecoveries;
use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Identity\SignIn\SignInAlerts;

/**
 * A customer locks or unlocks a domain, or asks for its transfer code
 * (THREAT-MODEL-PROVISIONING.md §4.33, PV-273 to PV-276, PV-279, PV-284).
 * The caller has already checked the session, `domains.manage` and, for an
 * unlock or a code, a fresh step-up (PV-273). Nothing here calls a
 * registrar or ever sees the code: the request is queued for the provider
 * worker, which emails the code to the account owner (PV-278).
 */
final readonly class DomainTransferOut
{
    /** PV-284, R-49: production registrars whose lock, code and status calls have shipped. A code list, not a setting. */
    public const array PRODUCTION_LOCKS = [];
    /** PV-275: requests per domain in WINDOW_SECONDS. */
    public const int LOCK_LIMIT = 5;
    public const int CODE_LIMIT = 3;
    public const int WINDOW_SECONDS = 86400;
    /** PV-280, domain management D-2: how long a domain stays unlocked. */
    public const int RELOCK_DAYS = 7;
    public const string UNLOCK_CHANGE = 'domain_unlock_requested';
    public const string CODE_CHANGE = 'domain_transfer_code_requested';
    private const string ID = '/^[a-f0-9]{32}$/D';

    /** @param list<string> $available "registrar:simulated|real" keys with lock calls here (PV-284) */
    public function __construct(
        private DomainLockStore $store,
        private Clock $clock,
        private AuditTrail $audit,
        private array $available,
        private ?SignInAlerts $alerts = null,
        private ?RecentEmailChanges $emailChanges = null,
        private ?RecentRecoveries $recoveries = null,
    ) {
    }

    public static function key(string $registrar, bool $simulated): string
    {
        return $registrar . ':' . ($simulated ? 'simulated' : 'real');
    }

    /**
     * PV-284: on staging every registrar is the simulator; production only the real calls that have shipped.
     *
     * @return list<string>
     */
    public static function availableIn(string $appEnv): array
    {
        $keys = [];
        foreach ($appEnv === 'production' ? self::PRODUCTION_LOCKS : RegistrarChoice::REGISTERS as $registrar) {
            $keys[] = self::key($registrar, $appEnv !== 'production');
        }

        return $keys;
    }

    /** PV-276, PV-285: the account's own domain, or null. */
    public function view(string $accountId, string $domainId): ?TransferOutView
    {
        if (preg_match(self::ID, $domainId) !== 1) {
            return null;
        }
        $state = $this->store->state($accountId, $domainId, $this->clock->now());
        if ($state === null) {
            return null;
        }
        $relock = $state->lock === DomainLockState::UNLOCKED && $state->lockChangedAt !== null && $state->transferStartedAt === null
            ? $state->lockChangedAt->modify('+' . self::RELOCK_DAYS . ' days')
            : null;

        return new TransferOutView(
            $state,
            in_array(self::key($state->registrar, $state->simulated), $this->available, true),
            $relock,
            max(0, self::CODE_LIMIT - $state->codeRequestsToday),
        );
    }

    /**
     * @param array<array-key, mixed> $input domain_id, locked (the step-up fields already removed)
     * @throws DomainTransferOutRefused
     */
    public function setLock(string $identityId, string $accountId, ClientContext $client, array $input): TransferOutView
    {
        $keys = array_keys($input);
        sort($keys);
        $domainId = $input['domain_id'] ?? null;
        $locked = $input['locked'] ?? null;
        if ($keys !== ['domain_id', 'locked'] || !is_string($domainId) || preg_match(self::ID, $domainId) !== 1 || !is_bool($locked)) {
            throw new DomainTransferOutRefused(DomainTransferOutRefused::MALFORMED);
        }

        return $this->request($identityId, $accountId, $client, $domainId, $locked ? LockRequest::LOCK : LockRequest::UNLOCK, self::LOCK_LIMIT);
    }

    /**
     * @param array<array-key, mixed> $input domain_id (the step-up fields already removed)
     * @throws DomainTransferOutRefused
     */
    public function requestCode(string $identityId, string $accountId, ClientContext $client, array $input): TransferOutView
    {
        $domainId = $input['domain_id'] ?? null;
        if (array_keys($input) !== ['domain_id'] || !is_string($domainId) || preg_match(self::ID, $domainId) !== 1) {
            throw new DomainTransferOutRefused(DomainTransferOutRefused::MALFORMED);
        }

        return $this->request($identityId, $accountId, $client, $domainId, LockRequest::AUTH_CODE, self::CODE_LIMIT);
    }

    private function request(string $identityId, string $accountId, ClientContext $client, string $domainId, string $kind, int $limit): TransferOutView
    {
        $details = ['actor' => $identityId, 'domain' => $domainId, 'kind' => $kind];
        // THREAT-MODEL-IDENTITY §6.34, T-70: no unlock and no code while the owner's
        // address change can still be undone; locking stays allowed.
        if ($kind !== LockRequest::LOCK && $this->emailChanges?->ownerAddressRecentlyChanged($accountId, $this->clock->now()) === true) {
            $this->audit->record(AuditEventType::DOMAIN_LOCK_REQUEST_REFUSED, AuditEvent::FAILURE, $client, $identityId, $accountId, $details + ['reason' => DomainTransferOutRefused::RECENT_EMAIL_CHANGE]);

            throw new DomainTransferOutRefused(DomainTransferOutRefused::RECENT_EMAIL_CHANGE);
        }
        // PV-345, T-81: likewise after support turned off the owner's two-step verification.
        if ($kind !== LockRequest::LOCK && $this->recoveries?->ownerRecentlyRecovered($accountId, $this->clock->now()) === true) {
            $this->audit->record(AuditEventType::DOMAIN_LOCK_REQUEST_REFUSED, AuditEvent::FAILURE, $client, $identityId, $accountId, $details + ['reason' => DomainTransferOutRefused::RECENT_RECOVERY]);

            throw new DomainTransferOutRefused(DomainTransferOutRefused::RECENT_RECOVERY);
        }
        $result = $this->store->add(new NewLockRequest($domainId, $accountId, $kind, $identityId, $this->clock->now()), $this->available, $limit, self::WINDOW_SECONDS);
        if ($result->result !== LockRequestResult::ADDED || $result->requestId === null) {
            $this->audit->record(AuditEventType::DOMAIN_LOCK_REQUEST_REFUSED, AuditEvent::FAILURE, $client, $identityId, $accountId, $details + ['reason' => $result->result]);

            throw new DomainTransferOutRefused($result->result, $result->retryAfter);
        }
        $this->audit->record(AuditEventType::DOMAIN_LOCK_REQUESTED, AuditEvent::SUCCESS, $client, $identityId, $accountId, $details + ['request' => $result->requestId]);
        // PV-279, DM-4: an unlock or a code is announced to the member who asked and to the owner, naming no domain.
        if ($kind !== LockRequest::LOCK && $this->alerts !== null) {
            $change = $kind === LockRequest::UNLOCK ? self::UNLOCK_CHANGE : self::CODE_CHANGE;
            $this->alerts->securityChanged($identityId, $client, $change);
            $owner = $this->store->ownerOf($accountId);
            if ($owner !== null && $owner !== $identityId) {
                $this->alerts->securityChanged($owner, $client, $change);
            }
        }

        return $this->view($accountId, $domainId) ?? throw new DomainTransferOutRefused(DomainTransferOutRefused::NOT_FOUND);
    }
}
