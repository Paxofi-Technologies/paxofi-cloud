<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingSalesStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitches;
use PaxofiCloud\Application\Operations\Switches\SwitchRefused;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The accounts staff name to buy hosting while "Hosting sales" is "Test
 * customers only" (THREAT-MODEL-HOSTING.md HO-94). A change needs the same
 * permission, fresh code and limits as the switches (OS-6). The audit has the
 * account, never the email address.
 */
final readonly class HostingTestCustomers
{
    public const int MAX = 20;

    /** @param \Closure(string, string, ClientContext): bool $verifyStaffCode */
    public function __construct(
        private HostingSalesStore $store,
        private RateLimiter $limiter,
        private Clock $clock,
        private StaffAuthorizer $authorizer,
        private \Closure $verifyStaffCode,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @return list<array{account_id: string, email: ?string, added_at: string}>
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function all(string $staffId, ClientContext $client): array
    {
        $this->authorizer->authorize($staffId, Permission::OperationsSwitchesManage, $client);

        return array_map(static fn (array $row): array => [
            'account_id' => $row['account_id'],
            'email' => $row['email'],
            'added_at' => $row['added_at']->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
        ], $this->store->testCustomers());
    }

    /**
     * @param array<array-key, mixed> $input email, code
     * @throws SwitchRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function add(string $staffId, ClientContext $client, array $input): void
    {
        $email = $this->begin($staffId, $client, $input, 'email');
        $accountId = $this->store->accountOwnedBy(hash('sha256', strtolower($email)));
        if ($accountId === null) {
            throw $this->refused($staffId, $client, SwitchRefused::CUSTOMER_NOT_FOUND);
        }
        if (!$this->store->isTestCustomer($accountId) && count($this->store->testCustomers()) >= self::MAX) {
            throw $this->refused($staffId, $client, SwitchRefused::LIST_FULL);
        }
        if (!$this->store->add($accountId, $staffId, $this->clock->now())) {
            throw $this->refused($staffId, $client, SwitchRefused::ALREADY_LISTED);
        }
        $this->audit->record(AuditEventType::HOSTING_TEST_CUSTOMERS_CHANGED, AuditEvent::SUCCESS, $client, accountId: $accountId, details: ['actor' => $staffId, 'change' => 'added']);
    }

    /**
     * @param array<array-key, mixed> $input account_id, code
     * @throws SwitchRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function remove(string $staffId, ClientContext $client, array $input): void
    {
        $accountId = $this->begin($staffId, $client, $input, 'account_id');
        if (!$this->store->remove($accountId)) {
            throw $this->refused($staffId, $client, SwitchRefused::CUSTOMER_NOT_FOUND);
        }
        $this->audit->record(AuditEventType::HOSTING_TEST_CUSTOMERS_CHANGED, AuditEvent::SUCCESS, $client, accountId: $accountId, details: ['actor' => $staffId, 'change' => 'removed']);
    }

    /**
     * Permission, limits and shape, then the fresh code.
     *
     * @param array<array-key, mixed> $input
     */
    private function begin(string $staffId, ClientContext $client, array $input, string $field): string
    {
        $this->authorizer->authorize($staffId, Permission::OperationsSwitchesManage, $client);
        $this->limit('staff:switch:' . $staffId, OperatingSwitches::ACTIONS_PER_HOUR, 3600);
        $keys = array_keys($input);
        sort($keys);
        $value = is_string($input[$field] ?? null) ? trim($input[$field]) : '';
        $valid = $field === 'email'
            ? strlen($value) <= 254 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false
            : preg_match('/^[a-f0-9]{32}$/D', $value) === 1;
        $expected = [$field, 'code'];
        sort($expected);
        if ($keys !== $expected || !$valid) {
            throw $this->refused($staffId, $client, SwitchRefused::INVALID);
        }
        $this->limit('staff:switch_step_up:' . $staffId, OperatingSwitches::STEP_UP_ATTEMPTS, OperatingSwitches::STEP_UP_WINDOW);
        $code = $input['code'] ?? null;
        if (!is_string($code) || !($this->verifyStaffCode)($staffId, $code, $client)) {
            throw $this->refused($staffId, $client, SwitchRefused::STEP_UP);
        }

        return $value;
    }

    private function refused(string $staffId, ClientContext $client, string $reason): SwitchRefused
    {
        $this->audit->record(AuditEventType::OPERATING_SWITCH_REFUSED, AuditEvent::FAILURE, $client, details: ['actor' => $staffId, 'switch' => 'hosting_sales', 'reason' => $reason]);

        return new SwitchRefused($reason);
    }

    private function limit(string $key, int $limit, int $window): void
    {
        $retry = $this->limiter->hit($key, $limit, $window);
        if ($retry > 0) {
            throw new SwitchRefused(SwitchRefused::THROTTLED, retryAfterSeconds: $retry);
        }
    }
}
