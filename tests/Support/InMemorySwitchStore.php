<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Operations\Switches\SwitchStore;

/** Operating switches in memory (OS-10): state rows and the append-only history. */
final class InMemorySwitchStore implements SwitchStore
{
    /** @var array<string, array{switch: string, scope: string, on: bool, level: ?string, changed_at: \DateTimeImmutable, changed_by: string}> */
    public array $switches = [];
    /** @var array<string, array{id: string, switch: string, scope: string, action: string, level: ?string, reason: string, requested_by: string, requested_at: \DateTimeImmutable, expires_at: ?\DateTimeImmutable, state: string, decided_by: ?string, decided_at: ?\DateTimeImmutable}> */
    public array $changes = [];
    public bool $fail = false;

    public function onSwitches(): array
    {
        if ($this->fail) {
            throw new \RuntimeException('database down');
        }
        $on = [];
        foreach ($this->switches as $row) {
            if ($row['on'] && $row['level'] === null) {
                $on[] = ['switch' => $row['switch'], 'scope' => $row['scope']];
            }
        }

        return $on;
    }

    public function states(): array
    {
        return array_values($this->switches);
    }

    public function changes(int $limit): array
    {
        return array_slice(array_reverse(array_values($this->changes)), 0, $limit);
    }

    public function lockSwitch(string $switch, string $scope, \DateTimeImmutable $now): bool
    {
        $this->switches[$switch . ':' . $scope] ??= ['switch' => $switch, 'scope' => $scope, 'on' => false, 'level' => null, 'changed_at' => $now, 'changed_by' => 'system'];

        return $this->switches[$switch . ':' . $scope]['on'];
    }

    public function changeForUpdate(string $id): ?array
    {
        return $this->changes[$id] ?? null;
    }

    public function openRequests(string $switch, string $scope): array
    {
        $ids = [];
        foreach ($this->changes as $change) {
            if ($change['switch'] === $switch && $change['scope'] === $scope && $change['action'] === 'turn_on' && $change['state'] === 'open') {
                $ids[] = $change['id'];
            }
        }

        return $ids;
    }

    public function addChange(string $id, string $switch, string $scope, string $action, string $reason, string $requestedBy, \DateTimeImmutable $at, ?\DateTimeImmutable $expiresAt, string $state, ?string $level = null): void
    {
        $this->changes[$id] = [
            'id' => $id, 'switch' => $switch, 'scope' => $scope, 'action' => $action, 'level' => $level, 'reason' => $reason,
            'requested_by' => $requestedBy, 'requested_at' => $at, 'expires_at' => $expiresAt, 'state' => $state,
            'decided_by' => null, 'decided_at' => null,
        ];
    }

    public function decide(string $id, string $state, string $by, \DateTimeImmutable $at): void
    {
        if (!isset($this->changes[$id])) {
            return;
        }
        $change = $this->changes[$id];
        $change['state'] = $state;
        $change['decided_by'] = $by;
        $change['decided_at'] = $at;
        $this->changes[$id] = $change;
    }

    public function orderLevels(): array
    {
        if ($this->fail) {
            throw new \RuntimeException('database down');
        }
        $levels = [];
        foreach ($this->switches as $row) {
            if ($row['switch'] === 'new_orders' && $row['level'] !== null) {
                $levels[] = ['scope' => $row['scope'], 'level' => $row['level']];
            }
        }

        return $levels;
    }

    public function lockLevel(string $switch, string $scope, \DateTimeImmutable $now): string
    {
        $this->switches[$switch . ':' . $scope] ??= ['switch' => $switch, 'scope' => $scope, 'on' => false, 'level' => 'off', 'changed_at' => $now, 'changed_by' => 'system'];

        return $this->switches[$switch . ':' . $scope]['level'] ?? 'off';
    }

    public function setLevel(string $switch, string $scope, string $level, string $by, \DateTimeImmutable $at, string $changeId): void
    {
        $this->switches[$switch . ':' . $scope] = ['switch' => $switch, 'scope' => $scope, 'on' => $level === 'on', 'level' => $level, 'changed_at' => $at, 'changed_by' => $by];
    }

    public function setSwitch(string $switch, string $scope, bool $on, string $by, \DateTimeImmutable $at, string $changeId): void
    {
        $this->switches[$switch . ':' . $scope] = ['switch' => $switch, 'scope' => $scope, 'on' => $on, 'level' => null, 'changed_at' => $at, 'changed_by' => $by];
    }
}
