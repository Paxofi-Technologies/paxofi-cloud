<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\HostingSalesStore;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;

/** The "Hosting sales" setting and its test customers in memory (HO-93, HO-94). */
final class InMemoryHostingSalesStore implements HostingSalesStore
{
    /** @var array<string, \DateTimeImmutable> account => when it was added */
    public array $listed = [];
    /** @var array<string, string> email => the account its owner has */
    public array $owners = [];
    public bool $fail = false;

    public function __construct(public ?string $level = 'off')
    {
    }

    public function level(OperatingSwitch $switch = OperatingSwitch::HostingSales): ?string
    {
        if ($this->fail) {
            throw new \RuntimeException('database down');
        }

        return $this->level;
    }

    public function isTestCustomer(string $accountId): bool
    {
        return isset($this->listed[$accountId]);
    }

    public function testCustomers(): array
    {
        $rows = [];
        foreach ($this->listed as $account => $at) {
            $email = array_search($account, $this->owners, true);
            $rows[] = ['account_id' => $account, 'email' => $email === false ? null : $email, 'added_at' => $at];
        }

        return $rows;
    }

    public function accountOwnedBy(string $emailLookup): ?string
    {
        foreach ($this->owners as $email => $account) {
            if (hash('sha256', $email) === $emailLookup) {
                return $account;
            }
        }

        return null;
    }

    public function add(string $accountId, string $staffId, \DateTimeImmutable $at): bool
    {
        if (isset($this->listed[$accountId])) {
            return false;
        }
        $this->listed[$accountId] = $at;

        return true;
    }

    public function remove(string $accountId): bool
    {
        $was = isset($this->listed[$accountId]);
        unset($this->listed[$accountId]);

        return $was;
    }
}
