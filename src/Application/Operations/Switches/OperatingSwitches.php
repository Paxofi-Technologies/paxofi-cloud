<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Operating switches in the admin console (THREAT-MODEL-OPERATING-SWITCHES.md).
 *
 * Turning a switch off is one staff member with a fresh step-up, at once
 * (OS-6). Turning one on is a request with a reason, approved by a different
 * staff member with their own fresh step-up within 24 hours (OS-7). Every
 * action is audited and emailed to every staff member who can manage switches
 * (OS-11). Only registrars whose calls are built can be switched (OS-3).
 * "New domain orders" (OS-14) and "Hosting sales" (OS-25) have a setting
 * instead (setLevel): a tighter one
 * is one person, a looser one is a request that a second person approves.
 */
final readonly class OperatingSwitches
{
    public const int REQUEST_HOURS = 24;
    public const int HISTORY = 50;
    public const int ACTIONS_PER_HOUR = 20;
    public const int STEP_UP_ATTEMPTS = 5;
    public const int STEP_UP_WINDOW = 900;
    private const string ID = '/^[a-f0-9]{32}$/D';

    /**
     * @param \Closure(string, string, ClientContext): bool $verifyStaffCode
     * @param \Closure(string, OperatingSwitch, string, string): void $alert action, switch, scope, new setting ('' for an on/off switch)
     * @param (\Closure(OperatingSwitch): bool)|null $ready false when something the switch depends on is not set up
     */
    public function __construct(
        private SwitchStore $store,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private StaffAuthorizer $authorizer,
        private \Closure $verifyStaffCode,
        private \Closure $alert,
        private AuditTrail $audit,
        private string $appEnv,
        private ?\Closure $ready = null,
    ) {
    }

    /**
     * Every switch with its state, open request and the history (OS-11).
     *
     * @return array{switches: list<array<string, mixed>>, history: list<array<string, mixed>>}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function board(string $staffId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::OperationsSwitchesView, $client);
        $now = $this->clock->now();
        $states = [];
        foreach ($this->store->states() as $row) {
            $states[$row['switch'] . ':' . $row['scope']] = $row;
        }
        $changes = $this->store->changes(self::HISTORY);
        $open = [];
        foreach ($changes as $change) {
            if ($change['state'] === 'open' && !self::expired($change, $now)) {
                $open[$change['switch'] . ':' . $change['scope']] ??= $change;
            }
        }
        $switches = [];
        foreach (OperatingSwitch::cases() as $switch) {
            foreach ($switch->scopes($this->appEnv) as $scope) {
                $key = $switch->value . ':' . $scope;
                $state = $states[$key] ?? null;
                $request = $open[$key] ?? null;
                $switches[] = [
                    'switch' => $switch->value,
                    'scope' => $scope,
                    'label' => $switch->label(),
                    'help' => $switch->help(),
                    'per_registrar' => $switch->perRegistrar(),
                    'on' => $state !== null && $state['on'],
                    // OS-14: the setting and the ones it may have, loosest first; null for an on/off switch.
                    'level' => $switch->hasLevels() ? ($state['level'] ?? OrderLevel::Off->value) : null,
                    'levels' => array_column($switch->levels($scope), 'value'),
                    'changed_at' => $state === null ? null : self::iso($state['changed_at']),
                    'changed_by' => $state['changed_by'] ?? null,
                    'request' => $request === null ? null : [
                        'id' => $request['id'],
                        'requested_by' => $request['requested_by'],
                        'requested_at' => self::iso($request['requested_at']),
                        'expires_at' => $request['expires_at'] === null ? null : self::iso($request['expires_at']),
                        'reason' => $request['reason'],
                        'level' => $request['level'],
                    ],
                ];
            }
        }
        $history = [];
        foreach ($changes as $change) {
            $history[] = [
                'id' => $change['id'],
                'switch' => $change['switch'],
                'scope' => $change['scope'],
                'action' => $change['action'],
                'level' => $change['level'],
                'reason' => $change['reason'],
                'requested_by' => $change['requested_by'],
                'requested_at' => self::iso($change['requested_at']),
                'state' => $change['state'] === 'open' && self::expired($change, $now) ? 'expired' : $change['state'],
                'decided_by' => $change['decided_by'],
                'decided_at' => $change['decided_at'] === null ? null : self::iso($change['decided_at']),
            ];
        }

        return ['switches' => $switches, 'history' => $history];
    }

    /**
     * OS-7: ask for a switch to be turned on.
     *
     * @param array<array-key, mixed> $input switch, scope, reason, code
     * @return array{id: string, expires_at: \DateTimeImmutable}
     * @throws SwitchRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function requestOn(string $staffId, ClientContext $client, array $input): array
    {
        [$switch, $scope, $reason] = $this->begin($staffId, $client, $input, ['code', 'reason', 'scope', 'switch'], false);
        if (!$this->isReady($switch)) {
            throw $this->refused($staffId, $client, new SwitchRefused(SwitchRefused::NOT_READY));
        }
        $now = $this->clock->now();
        $expires = $now->modify('+' . self::REQUEST_HOURS . ' hours');
        $id = bin2hex(random_bytes(16));
        $refusal = $this->transactions->transaction(function () use ($switch, $scope, $reason, $staffId, $now, $expires, $id, $client): ?string {
            if ($this->store->lockSwitch($switch->value, $scope, $now)) {
                return SwitchRefused::ALREADY_ON;
            }
            foreach ($this->store->openRequests($switch->value, $scope) as $openId) {
                $open = $this->store->changeForUpdate($openId);
                if ($open !== null && !self::expired($open, $now)) {
                    return SwitchRefused::PENDING;
                }
                $this->expire($openId, $switch, $scope, $now, $client);
            }
            $this->store->addChange($id, $switch->value, $scope, 'turn_on', $reason, $staffId, $now, $expires, 'open');

            return null;
        });
        if ($refusal !== null) {
            throw $this->refused($staffId, $client, new SwitchRefused($refusal));
        }
        $this->audited(AuditEventType::OPERATING_SWITCH_REQUESTED, $client, $switch, $scope, ['actor' => $staffId, 'change' => $id]);
        ($this->alert)('requested', $switch, $scope, '');

        return ['id' => $id, 'expires_at' => $expires];
    }

    /**
     * OS-16, OS-25: change the setting of a switch that has one. A tighter
     * setting applies at once and cancels open requests; a looser one waits
     * for a different staff member.
     *
     * @param array<array-key, mixed> $input switch, scope, level, reason, code
     * @return array{applied: bool, id: string, expires_at: ?\DateTimeImmutable}
     * @throws SwitchRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function setLevel(string $staffId, ClientContext $client, array $input): array
    {
        [$switch, $scope, $reason, $level] = $this->begin($staffId, $client, $input, ['code', 'level', 'reason', 'scope', 'switch'], true);
        if ($level === null) {
            throw $this->refused($staffId, $client, new SwitchRefused(SwitchRefused::INVALID, ['level' => 'unknown']));
        }
        $now = $this->clock->now();
        $expires = $now->modify('+' . self::REQUEST_HOURS . ' hours');
        $id = bin2hex(random_bytes(16));
        /** @var array{0: ?string, 1: bool} $result */
        $result = $this->transactions->transaction(function () use ($switch, $scope, $level, $reason, $staffId, $now, $expires, $id, $client): array {
            $current = OrderLevel::from($this->store->lockLevel($switch->value, $scope, $now));
            $open = $this->store->openRequests($switch->value, $scope);
            if ($level->looserThan($current)) {
                foreach ($open as $openId) {
                    $change = $this->store->changeForUpdate($openId);
                    if ($change !== null && !self::expired($change, $now)) {
                        return [SwitchRefused::PENDING, false];
                    }
                    $this->expire($openId, $switch, $scope, $now, $client);
                }
                $this->store->addChange($id, $switch->value, $scope, 'turn_on', $reason, $staffId, $now, $expires, 'open', $level->value);

                return [null, false];
            }
            if ($level === $current && $open === []) {
                return [SwitchRefused::ALREADY_SET, false];
            }
            foreach ($open as $openId) {
                // OS-T8: an earlier request never undoes a tighter setting.
                $this->store->decide($openId, 'cancelled', $staffId, $now);
            }
            $this->store->addChange($id, $switch->value, $scope, 'turn_off', $reason, $staffId, $now, null, 'done', $level->value);
            $this->store->setLevel($switch->value, $scope, $level->value, $staffId, $now, $id);

            return [null, true];
        });
        [$refusal, $applied] = $result;
        if ($refusal !== null) {
            throw $this->refused($staffId, $client, new SwitchRefused($refusal));
        }
        $this->audited($applied ? AuditEventType::OPERATING_SWITCH_SET : AuditEventType::OPERATING_SWITCH_REQUESTED, $client, $switch, $scope, ['actor' => $staffId, 'change' => $id, 'level' => $level->value]);
        ($this->alert)($applied ? 'set' : 'requested', $switch, $scope, $level->value);

        return ['applied' => $applied, 'id' => $id, 'expires_at' => $applied ? null : $expires];
    }

    /**
     * OS-7, OS-16: a different staff member approves, and the switch is on or
     * has the setting that was asked for.
     *
     * @param array<array-key, mixed> $input id, code
     * @return string 'on', or the new setting
     * @throws SwitchRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function approve(string $staffId, ClientContext $client, array $input): string
    {
        $id = $this->beginWithId($staffId, $client, $input);
        $now = $this->clock->now();
        /** @var array{0: ?string, 1: ?OperatingSwitch, 2: string, 3: ?string, 4: ?OrderLevel} $result */
        $result = $this->transactions->transaction(function () use ($id, $staffId, $now, $client): array {
            $change = $this->store->changeForUpdate($id);
            $switch = $change === null ? null : OperatingSwitch::tryFrom($change['switch']);
            if ($change === null || $switch === null || $change['action'] !== 'turn_on' || $change['state'] !== 'open') {
                return [SwitchRefused::NOT_FOUND, null, '', null, null];
            }
            if (self::expired($change, $now)) {
                $this->expire($id, $switch, $change['scope'], $now, $client);

                return [SwitchRefused::EXPIRED, null, '', null, null];
            }
            if ($change['requested_by'] === $staffId) {
                return [SwitchRefused::SELF_APPROVAL, null, '', null, null];
            }
            if (!$switch->allows($change['scope'], $this->appEnv)) {
                return [SwitchRefused::UNAVAILABLE, null, '', null, null];
            }
            if (!$this->isReady($switch)) {
                return [SwitchRefused::NOT_READY, null, '', null, null];
            }
            if ($switch->hasLevels()) {
                $level = OrderLevel::tryFrom($change['level'] ?? '');
                if ($level === null || !in_array($level, $switch->levels($change['scope']), true)) {
                    return [SwitchRefused::UNAVAILABLE, null, '', null, null];
                }
                $this->store->lockLevel($switch->value, $change['scope'], $now);
                $this->store->decide($id, 'approved', $staffId, $now);
                $this->store->setLevel($switch->value, $change['scope'], $level->value, $staffId, $now, $id);

                return [null, $switch, $change['scope'], $change['requested_by'], $level];
            }
            $this->store->lockSwitch($switch->value, $change['scope'], $now);
            $this->store->decide($id, 'approved', $staffId, $now);
            $this->store->setSwitch($switch->value, $change['scope'], true, $staffId, $now, $id);

            return [null, $switch, $change['scope'], $change['requested_by'], null];
        });
        [$refusal, $switch, $scope, $requestedBy, $level] = $result;
        if ($refusal !== null || $switch === null) {
            throw $this->refused($staffId, $client, new SwitchRefused($refusal ?? SwitchRefused::NOT_FOUND));
        }
        if ($level !== null) {
            $this->audited(AuditEventType::OPERATING_SWITCH_SET, $client, $switch, $scope, ['actor' => $staffId, 'requested_by' => (string) $requestedBy, 'change' => $id, 'level' => $level->value]);
            ($this->alert)('approved', $switch, $scope, $level->value);

            return $level->value;
        }
        $this->audited(AuditEventType::OPERATING_SWITCH_ON, $client, $switch, $scope, ['actor' => $staffId, 'requested_by' => (string) $requestedBy, 'change' => $id]);
        ($this->alert)('turned_on', $switch, $scope, '');

        return 'on';
    }

    /**
     * OS-7: the person who asked withdraws the request.
     *
     * @param array<array-key, mixed> $input id, code
     * @throws SwitchRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function cancel(string $staffId, ClientContext $client, array $input): void
    {
        $id = $this->beginWithId($staffId, $client, $input);
        $now = $this->clock->now();
        /** @var array{0: ?string, 1: ?OperatingSwitch, 2: string} $result */
        $result = $this->transactions->transaction(function () use ($id, $staffId, $now): array {
            $change = $this->store->changeForUpdate($id);
            $switch = $change === null ? null : OperatingSwitch::tryFrom($change['switch']);
            if ($change === null || $switch === null || $change['state'] !== 'open') {
                return [SwitchRefused::NOT_FOUND, null, ''];
            }
            if ($change['requested_by'] !== $staffId) {
                return [SwitchRefused::NOT_REQUESTER, null, ''];
            }
            $this->store->decide($id, 'cancelled', $staffId, $now);

            return [null, $switch, $change['scope']];
        });
        [$refusal, $switch, $scope] = $result;
        if ($refusal !== null || $switch === null) {
            throw $this->refused($staffId, $client, new SwitchRefused($refusal ?? SwitchRefused::NOT_FOUND));
        }
        $this->audited(AuditEventType::OPERATING_SWITCH_REQUEST_CANCELLED, $client, $switch, $scope, ['actor' => $staffId, 'change' => $id]);
        ($this->alert)('request_cancelled', $switch, $scope, '');
    }

    /**
     * OS-6: one staff member turns a switch off at once; open requests for it are cancelled (OS-T8).
     *
     * @param array<array-key, mixed> $input switch, scope, reason, code
     * @throws SwitchRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function turnOff(string $staffId, ClientContext $client, array $input): void
    {
        [$switch, $scope, $reason] = $this->begin($staffId, $client, $input, ['code', 'reason', 'scope', 'switch'], false);
        $now = $this->clock->now();
        $id = bin2hex(random_bytes(16));
        $refusal = $this->transactions->transaction(function () use ($switch, $scope, $reason, $staffId, $now, $id): ?string {
            $on = $this->store->lockSwitch($switch->value, $scope, $now);
            $open = $this->store->openRequests($switch->value, $scope);
            if (!$on && $open === []) {
                return SwitchRefused::ALREADY_OFF;
            }
            foreach ($open as $openId) {
                $this->store->decide($openId, 'cancelled', $staffId, $now);
            }
            $this->store->addChange($id, $switch->value, $scope, 'turn_off', $reason, $staffId, $now, null, 'done');
            $this->store->setSwitch($switch->value, $scope, false, $staffId, $now, $id);

            return null;
        });
        if ($refusal !== null) {
            throw $this->refused($staffId, $client, new SwitchRefused($refusal));
        }
        $this->audited(AuditEventType::OPERATING_SWITCH_OFF, $client, $switch, $scope, ['actor' => $staffId, 'change' => $id]);
        ($this->alert)('turned_off', $switch, $scope, '');
    }

    /**
     * The shared checks for requestOn, turnOff and setLevel: permission, limits, shape, scope, then the step-up.
     *
     * @param array<array-key, mixed> $input
     * @param list<string> $fields
     * @return array{0: OperatingSwitch, 1: string, 2: string, 3: ?OrderLevel}
     */
    private function begin(string $staffId, ClientContext $client, array $input, array $fields, bool $levels): array
    {
        $this->authorizer->authorize($staffId, Permission::OperationsSwitchesManage, $client);
        $this->limit('staff:switch:' . $staffId, self::ACTIONS_PER_HOUR, 3600);
        $keys = array_keys($input);
        sort($keys);
        $switch = is_string($input['switch'] ?? null) ? OperatingSwitch::tryFrom($input['switch']) : null;
        $scope = $input['scope'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $errors = [];
        if ($keys !== $fields) {
            $errors['body'] = 'unexpected_fields';
        }
        if ($switch === null) {
            $errors['switch'] = 'unknown';
        }
        $level = is_string($input['level'] ?? null) ? OrderLevel::tryFrom($input['level']) : null;
        if ($levels && $level === null) {
            $errors['level'] = 'unknown';
        }
        if (!is_string($scope)) {
            $errors['scope'] = 'invalid';
        }
        if ($reason === '' || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/u', $reason) === 1) {
            $errors['reason'] = 'required';
        }
        if ($errors !== [] || $switch === null || !is_string($scope)) {
            throw $this->refused($staffId, $client, new SwitchRefused(SwitchRefused::INVALID, $errors));
        }
        // OS-14, OS-15: a setting only where the switch has settings, and only one this scope may have.
        $fits = $switch->hasLevels() === $levels && ($level === null || in_array($level, $switch->levels($scope), true));
        if (!$fits || !$switch->allows($scope, $this->appEnv)) {
            // OS-3, OS-T6: a registrar whose call is not built cannot be switched.
            throw $this->refused($staffId, $client, new SwitchRefused(SwitchRefused::UNAVAILABLE));
        }
        $this->stepUp($staffId, $client, $input);

        return [$switch, $scope, $reason, $level];
    }

    /** @param array<array-key, mixed> $input */
    private function beginWithId(string $staffId, ClientContext $client, array $input): string
    {
        $this->authorizer->authorize($staffId, Permission::OperationsSwitchesManage, $client);
        $this->limit('staff:switch:' . $staffId, self::ACTIONS_PER_HOUR, 3600);
        $keys = array_keys($input);
        sort($keys);
        $id = $input['id'] ?? null;
        if ($keys !== ['code', 'id'] || !is_string($id) || preg_match(self::ID, $id) !== 1) {
            throw $this->refused($staffId, $client, new SwitchRefused(SwitchRefused::INVALID));
        }
        $this->stepUp($staffId, $client, $input);

        return $id;
    }

    /** @param array<array-key, mixed> $input */
    private function stepUp(string $staffId, ClientContext $client, array $input): void
    {
        $this->limit('staff:switch_step_up:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        $code = $input['code'] ?? null;
        if (!is_string($code) || !($this->verifyStaffCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, new SwitchRefused(SwitchRefused::STEP_UP));
        }
    }

    private function isReady(OperatingSwitch $switch): bool
    {
        return $this->ready === null || ($this->ready)($switch);
    }

    private function expire(string $id, OperatingSwitch $switch, string $scope, \DateTimeImmutable $now, ClientContext $client): void
    {
        $this->store->decide($id, 'expired', 'system', $now);
        $this->audited(AuditEventType::OPERATING_SWITCH_REQUEST_EXPIRED, $client, $switch, $scope, ['change' => $id]);
    }

    /** @param array{expires_at: ?\DateTimeImmutable} $change */
    private static function expired(array $change, \DateTimeImmutable $now): bool
    {
        return $change['expires_at'] !== null && $change['expires_at'] <= $now;
    }

    /** @param array<string, string> $details */
    private function audited(string $type, ClientContext $client, OperatingSwitch $switch, string $scope, array $details): void
    {
        $this->audit->record($type, AuditEvent::SUCCESS, $client, details: ['switch' => $switch->value, 'scope' => $scope === '' ? 'all' : $scope] + $details);
    }

    private function refused(string $staffId, ClientContext $client, SwitchRefused $e): SwitchRefused
    {
        $this->audit->record(AuditEventType::OPERATING_SWITCH_REFUSED, AuditEvent::FAILURE, $client, details: ['actor' => $staffId, 'reason' => $e->reason]);

        return $e;
    }

    private function limit(string $key, int $limit, int $window): void
    {
        $retry = $this->limiter->hit($key, $limit, $window);
        if ($retry > 0) {
            throw new SwitchRefused(SwitchRefused::THROTTLED, retryAfterSeconds: $retry);
        }
    }

    private static function iso(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
    }
}
