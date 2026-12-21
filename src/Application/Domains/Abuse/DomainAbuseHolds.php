<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Abuse;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Staff put a domain on abuse hold, record the registrar-side hold, and lift
 * a hold (THREAT-MODEL-PROVISIONING.md §4.39, PV-336 to PV-340). Each needs
 * `service.suspend.abuse` and the member's own fresh code; a hold is lifted
 * by a different member from the one who placed it. Every action and refusal
 * is audited with the domain, the member and the category, never the
 * written reason. The account owner is emailed when a hold is placed and
 * when it is lifted. Nothing here calls a registrar and nothing happens
 * automatically (PV-342).
 */
final readonly class DomainAbuseHolds
{
    public const int ACTIONS_PER_HOUR = 30;
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    public const int REASON_MAX = 500;
    private const string ID = '/^[a-f0-9]{32}$/D';

    /** @param \Closure(string, string, ClientContext): bool $verifyCode */
    public function __construct(
        private DomainAbuseHoldStore $store,
        private StaffAuthorizer $authorizer,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private Clock $clock,
        private AuditTrail $audit,
        private EmailOutbox $outbox,
        private Logger $logger,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input domain_id, category, reason, code
     * @throws DomainAbuseHoldRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function place(string $staffId, ClientContext $client, array $input): AbuseHoldView
    {
        $actor = $this->start($staffId, $client, $input, ['category', 'code', 'domain_id', 'reason'], AuditEventType::DOMAIN_ABUSE_HOLD_REFUSED);
        $category = $input['category'];
        if (!is_string($category) || !in_array($category, AbuseHoldView::CATEGORIES, true)) {
            throw $this->refused($client, null, $actor, DomainAbuseHoldRefused::INVALID);
        }
        $this->stepUp($staffId, $client, $input, $actor);
        $result = $this->store->place($actor['domain'], $category, self::reason($input), $staffId, $this->clock->now());
        if ($result->result !== AbuseHoldResult::DONE) {
            throw $this->refused($client, $result->accountId, $actor, $result->result);
        }
        $this->audit->record(AuditEventType::DOMAIN_ABUSE_HOLD_PLACED, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: $actor + [
            'hold' => (string) $result->holdId,
            'category' => $category,
        ]);
        $this->tellOwner($result, 'placed');

        return $this->store->open($actor['domain']) ?? throw new DomainAbuseHoldRefused(DomainAbuseHoldRefused::NOT_FOUND);
    }

    /**
     * PV-337: staff put the hold on in the registrar's own dashboard, then record it here.
     *
     * @param array<array-key, mixed> $input domain_id, code
     * @throws DomainAbuseHoldRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function recordRegistrarHold(string $staffId, ClientContext $client, array $input): AbuseHoldView
    {
        $actor = $this->start($staffId, $client, $input, ['code', 'domain_id'], AuditEventType::DOMAIN_ABUSE_HOLD_REFUSED);
        $this->stepUp($staffId, $client, $input, $actor);
        $result = $this->store->recordRegistrarHold($actor['domain'], $staffId, $this->clock->now());
        if ($result->result !== AbuseHoldResult::DONE) {
            throw $this->refused($client, $result->accountId, $actor, $result->result);
        }
        $this->audit->record(AuditEventType::DOMAIN_ABUSE_REGISTRAR_HOLD_RECORDED, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: $actor + [
            'hold' => (string) $result->holdId,
        ]);

        return $this->store->open($actor['domain']) ?? throw new DomainAbuseHoldRefused(DomainAbuseHoldRefused::NOT_FOUND);
    }

    /**
     * PV-338: a second person lifts the hold, with a reason and a fresh code.
     *
     * @param array<array-key, mixed> $input domain_id, reason, code
     * @throws DomainAbuseHoldRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function release(string $staffId, ClientContext $client, array $input): void
    {
        $actor = $this->start($staffId, $client, $input, ['code', 'domain_id', 'reason'], AuditEventType::DOMAIN_ABUSE_HOLD_REFUSED);
        $this->stepUp($staffId, $client, $input, $actor);
        $result = $this->store->release($actor['domain'], self::reason($input), $staffId, $this->clock->now());
        if ($result->result !== AbuseHoldResult::DONE) {
            throw $this->refused($client, $result->accountId, $actor, $result->result);
        }
        $this->audit->record(AuditEventType::DOMAIN_ABUSE_HOLD_RELEASED, AuditEvent::SUCCESS, $client, accountId: $result->accountId, details: $actor + [
            'hold' => (string) $result->holdId,
            'category' => (string) $result->category,
        ]);
        $this->tellOwner($result, 'lifted');
    }

    /**
     * Permission, limits and the request's shape, before any code is checked.
     *
     * @param array<array-key, mixed> $input
     * @param list<string> $expected the sorted keys
     * @return array{actor: string, domain: string}
     */
    private function start(string $staffId, ClientContext $client, array $input, array $expected, string $refusal): array
    {
        $this->authorizer->authorize($staffId, Permission::ServiceSuspendAbuse, $client);
        foreach ([['staff:abuse_hold:', self::ACTIONS_PER_HOUR, 3600], ['staff:abuse_hold_step_up:', self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW]] as [$key, $limit, $window]) {
            $retry = $this->limiter->hit($key . $staffId, $limit, $window);
            if ($retry > 0) {
                throw new DomainAbuseHoldRefused(DomainAbuseHoldRefused::THROTTLED, $retry);
            }
        }
        $keys = array_keys($input);
        sort($keys);
        $domainId = $input['domain_id'] ?? null;
        $reasonOk = !in_array('reason', $expected, true)
            || preg_match('/^[^\p{Cc}]{1,' . self::REASON_MAX . '}$/Du', self::reason($input)) === 1;
        if ($keys !== $expected || !is_string($domainId) || preg_match(self::ID, $domainId) !== 1 || !$reasonOk) {
            $this->audit->record($refusal, AuditEvent::FAILURE, $client, details: ['actor' => $staffId, 'reason' => DomainAbuseHoldRefused::INVALID]);

            throw new DomainAbuseHoldRefused(DomainAbuseHoldRefused::INVALID);
        }

        return ['actor' => $staffId, 'domain' => $domainId];
    }

    /**
     * @param array<array-key, mixed> $input
     * @param array{actor: string, domain: string} $actor
     */
    private function stepUp(string $staffId, ClientContext $client, array $input, array $actor): void
    {
        $code = $input['code'] ?? null;
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            throw $this->refused($client, null, $actor, DomainAbuseHoldRefused::STEP_UP);
        }
    }

    /** @param array<array-key, mixed> $input */
    private static function reason(array $input): string
    {
        return is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
    }

    /** @param array{actor: string, domain: string} $actor */
    private function refused(ClientContext $client, ?string $accountId, array $actor, string $reason): DomainAbuseHoldRefused
    {
        $this->audit->record(AuditEventType::DOMAIN_ABUSE_HOLD_REFUSED, AuditEvent::FAILURE, $client, accountId: $accountId, details: $actor + ['reason' => $reason]);

        return new DomainAbuseHoldRefused($reason);
    }

    /** PV-339: best effort; the hold and its audit record stand either way. Never the written reason. */
    private function tellOwner(AbuseHoldResult $result, string $outcome): void
    {
        if ($result->ownerEmail === null || $result->ownerName === null || $result->domainName === null || $result->category === null) {
            $this->logger->warning('domains.abuse_hold_no_owner', ['hold' => $result->holdId]);

            return;
        }
        try {
            $this->outbox->enqueue(new EmailAddress($result->ownerEmail), EmailTemplates::DOMAIN_ABUSE_HOLD, [
                'name' => $result->ownerName,
                'domain' => $result->domainName,
                'category' => $result->category,
                'outcome' => $outcome,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('domains.abuse_hold_email_failed', ['hold' => $result->holdId, 'error' => $e::class]);
        }
    }
}
