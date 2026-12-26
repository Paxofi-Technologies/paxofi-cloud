<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/** What staff do about the registrars' own renewals (THREAT-MODEL-EXISTING-DOMAINS.md ED-26 to ED-28). */
final readonly class RenewalGuardAdmin
{
    /** ED-28: these do not tell us, so staff look on the registrar's own site. */
    public const array BY_HAND = ['namecheap', 'dynadot', 'go54'];
    /** ED-28: asked again after this. */
    public const int CHECK_DAYS = 90;
    private const string ID = '/^[a-f0-9]{32}$/D';

    /** @param \Closure(string, string, ClientContext): bool $verifyCode staff ID, code, client */
    public function __construct(
        private StaffAuthorizer $authorizer,
        private RenewalGuardStore $store,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
    }

    /**
     * @param array{on: int, off: int, unknown: int, checked_at: ?\DateTimeImmutable}|null $summary
     * @return array{on: int, off: int, unknown: int, by_hand: bool, checked_at: ?string, check_due: bool}
     */
    public static function state(string $registrar, ?array $summary, \DateTimeImmutable $now): array
    {
        $checked = $summary['checked_at'] ?? null;
        $byHand = in_array($registrar, self::BY_HAND, true);

        return [
            'on' => $summary['on'] ?? 0, 'off' => $summary['off'] ?? 0, 'unknown' => $summary['unknown'] ?? 0, 'by_hand' => $byHand,
            'checked_at' => $checked?->format(\DATE_ATOM),
            'check_due' => $byHand && ($checked === null || $checked < $now->modify('-' . self::CHECK_DAYS . ' days')),
        ];
    }

    /**
     * @param array<array-key, mixed> $input id, code
     * @throws ExistingDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function turnOff(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::DomainsLink, $client);
        $id = $input['id'] ?? null;
        $code = $input['code'] ?? null;
        if (count($input) !== 2 || !is_string($id) || preg_match(self::ID, $id) !== 1 || !is_string($code)) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        // The same tries as the other changes on this page.
        $retry = $this->limiter->hit('existing-domains:code:' . $staffId, DomainAssignments::CODE_ATTEMPTS, DomainAssignments::CODE_WINDOW);
        if ($retry > 0) {
            throw new ExistingDomainRefused(ExistingDomainRefused::THROTTLED, $retry);
        }
        $details = ['actor' => $staffId, 'entry' => $id];
        if (!($this->verifyCode)($staffId, $code, $client)) {
            $this->audit->record(AuditEventType::REGISTRAR_RENEWAL_OFF_REQUESTED, AuditEvent::FAILURE, $client, details: $details + ['reason' => ExistingDomainRefused::STEP_UP]);

            throw new ExistingDomainRefused(ExistingDomainRefused::STEP_UP);
        }
        if (!$this->store->ask($id, $staffId, $this->clock->now())) {
            throw new ExistingDomainRefused(ExistingDomainRefused::NOT_FOUND);
        }
        $this->audit->record(AuditEventType::REGISTRAR_RENEWAL_OFF_REQUESTED, AuditEvent::SUCCESS, $client, details: $details);
    }

    /**
     * Staff looked into a renewal nobody paid for here.
     *
     * @param array<array-key, mixed> $input id
     * @throws ExistingDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function close(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::ProvisioningJobManage, $client);
        $id = $input['id'] ?? null;
        if (count($input) !== 1 || !is_string($id) || preg_match(self::ID, $id) !== 1) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        if (!$this->store->closeUnpaid($id, $staffId, $this->clock->now())) {
            throw new ExistingDomainRefused(ExistingDomainRefused::NOT_FOUND);
        }
        $this->audit->record(AuditEventType::REGISTRAR_RENEWAL_CLOSED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'renewal' => $id]);
    }

    /**
     * ED-28: staff looked on the registrar's own site and it is off there.
     *
     * @param array<array-key, mixed> $input registrar
     * @throws ExistingDomainRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function checked(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::ProvisioningJobManage, $client);
        $registrar = $input['registrar'] ?? null;
        if (count($input) !== 1 || !is_string($registrar) || !in_array($registrar, self::BY_HAND, true)) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        $this->store->recordCheck($registrar, $staffId, $this->clock->now());
        $this->audit->record(AuditEventType::REGISTRAR_RENEWAL_CHECKED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'registrar' => $registrar]);
    }
}
