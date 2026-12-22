<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\MfaResetStore;
use PaxofiCloud\Application\Contracts\RecentRecoveries;

/** Mirrors MysqlMfaResetStore in memory over the in-memory identity and MFA stores (integration tests prove the SQL). */
final class InMemoryMfaResetStore implements MfaResetStore, RecentRecoveries
{
    /** @var array<string, array{id: string, identity_id: string, staff_id: string, approved_by: ?string, checks: list<string>, reference: string, token_hash: ?string, created_at: \DateTimeImmutable, approved_at: ?\DateTimeImmutable, effective_at: ?\DateTimeImmutable, cancelled_at: ?\DateTimeImmutable, cancelled_by: ?string, completed_at: ?\DateTimeImmutable}> */
    public array $resets = [];

    public function __construct(private InMemoryIdentityStore $identities, private InMemoryMfaStore $mfa)
    {
    }

    public function customerWithMfaForUpdate(string $emailLookup): ?array
    {
        foreach ($this->identities->identities as $row) {
            if ($row['lookup'] === $emailLookup && $row['status'] === 'active' && ($this->mfa->totp[$row['id']]['confirmed'] ?? false)) {
                return ['id' => $row['id'], 'account_id' => $row['account_id'], 'email' => $row['email'], 'full_name' => $row['full_name']];
            }
        }

        return null;
    }

    public function hasOpenReset(string $identityId, \DateTimeImmutable $requestCutoff): bool
    {
        foreach ($this->resets as $row) {
            if ($row['identity_id'] === $identityId && self::isOpen($row) && ($row['approved_at'] !== null || $row['created_at'] > $requestCutoff)) {
                return true;
            }
        }

        return false;
    }

    public function request(string $id, string $identityId, string $staffId, array $checks, string $reference, \DateTimeImmutable $now): void
    {
        $this->resets[$id] = [
            'id' => $id, 'identity_id' => $identityId, 'staff_id' => $staffId, 'approved_by' => null, 'checks' => $checks, 'reference' => $reference,
            'token_hash' => null, 'created_at' => $now, 'approved_at' => null, 'effective_at' => null,
            'cancelled_at' => null, 'cancelled_by' => null, 'completed_at' => null,
        ];
    }

    public function awaitingApprovalForUpdate(string $id, \DateTimeImmutable $requestCutoff): ?array
    {
        $row = $this->resets[$id] ?? null;
        if ($row === null || !self::isOpen($row) || $row['approved_at'] !== null || $row['created_at'] <= $requestCutoff) {
            return null;
        }
        $identity = $this->identities->identities[$row['identity_id']] ?? null;
        if ($identity === null || $identity['status'] !== 'active' || !($this->mfa->totp[$row['identity_id']]['confirmed'] ?? false)) {
            return null;
        }

        return [
            'id' => $id, 'staff_id' => $row['staff_id'], 'identity_id' => $row['identity_id'],
            'account_id' => $identity['account_id'], 'email' => $identity['email'], 'full_name' => $identity['full_name'],
        ];
    }

    public function approve(string $id, string $approverId, string $cancelTokenHash, \DateTimeImmutable $now, \DateTimeImmutable $effectiveAt): void
    {
        $row = $this->resets[$id] ?? throw new \LogicException('No reset ' . $id . '.');
        if ($approverId === $row['staff_id']) {
            throw new \LogicException('chk_mfa_resets_second_person');
        }
        $row['approved_by'] = $approverId;
        $row['approved_at'] = $now;
        $row['effective_at'] = $effectiveAt;
        $row['token_hash'] = $cancelTokenHash;
        $this->resets[$id] = $row;
    }

    public function ownerRecentlyRecovered(string $accountId, \DateTimeImmutable $now): bool
    {
        $since = $now->modify('-' . RecentRecoveries::HOLD_SECONDS . ' seconds');
        foreach ($this->resets as $row) {
            $identity = $this->identities->identities[$row['identity_id']] ?? null;
            if ($identity !== null && $identity['account_id'] === $accountId && $row['completed_at'] !== null && $row['completed_at'] > $since) {
                return true;
            }
        }

        return false;
    }

    public function cancelByToken(string $cancelTokenHash, \DateTimeImmutable $now): ?array
    {
        foreach ($this->resets as $id => $row) {
            if ($row['token_hash'] !== null && $row['token_hash'] === $cancelTokenHash && self::isOpen($row) && $row['approved_at'] !== null) {
                return $this->cancel($id, 'customer', $now);
            }
        }

        return null;
    }

    public function cancelForIdentity(string $identityId, string $cancelledBy, \DateTimeImmutable $now): ?string
    {
        $id = $this->open($identityId);

        return $id === null ? null : $this->cancel($id, $cancelledBy, $now)['id'];
    }

    public function cancelById(string $id, string $cancelledBy, \DateTimeImmutable $now): ?array
    {
        if (!isset($this->resets[$id]) || !self::isOpen($this->resets[$id])) {
            return null;
        }
        $approved = $this->resets[$id]['approved_at'] !== null;

        return $this->cancel($id, $cancelledBy, $now) + ['approved' => $approved];
    }

    public function openResetEffectiveAt(string $identityId): ?\DateTimeImmutable
    {
        $id = $this->open($identityId);

        return $id === null ? null : $this->resets[$id]['effective_at'];
    }

    public function completeDue(string $identityId, \DateTimeImmutable $now): ?string
    {
        $id = $this->open($identityId);
        $effective = $id === null ? null : $this->resets[$id]['effective_at'];
        if ($id === null || $effective === null || $effective > $now) {
            return null;
        }
        unset($this->mfa->totp[$identityId]);
        foreach ($this->mfa->codes as $key => $code) {
            if ($code['identity_id'] === $identityId) {
                unset($this->mfa->codes[$key]);
            }
        }
        $row = $this->resets[$id];
        $row['completed_at'] = $now;
        $this->resets[$id] = $row;

        return $id;
    }

    public function recent(\DateTimeImmutable $since): array
    {
        $out = [];
        foreach ($this->resets as $row) {
            if ($row['created_at'] >= $since) {
                $out[] = [
                    'id' => $row['id'],
                    'email' => $this->identities->identities[$row['identity_id']]['email'] ?? '',
                    'staff_id' => $row['staff_id'],
                    'approved_by' => $row['approved_by'],
                    'checks' => $row['checks'],
                    'reference' => $row['reference'],
                    'created_at' => $row['created_at'],
                    'approved_at' => $row['approved_at'],
                    'effective_at' => $row['effective_at'],
                    'cancelled_at' => $row['cancelled_at'],
                    'cancelled_by' => $row['cancelled_by'],
                    'completed_at' => $row['completed_at'],
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => $b['created_at'] <=> $a['created_at']);

        return $out;
    }

    private function open(string $identityId): ?string
    {
        foreach ($this->resets as $id => $row) {
            if ($row['identity_id'] === $identityId && self::isOpen($row) && $row['approved_at'] !== null) {
                return $id;
            }
        }

        return null;
    }

    /** @return array{id: string, identity_id: string} */
    private function cancel(string $id, string $by, \DateTimeImmutable $now): array
    {
        $row = $this->resets[$id] ?? throw new \LogicException('No reset ' . $id . '.');
        $row['cancelled_at'] = $now;
        $row['cancelled_by'] = $by;
        $this->resets[$id] = $row;

        return ['id' => $id, 'identity_id' => $row['identity_id']];
    }

    /** @param array{cancelled_at: ?\DateTimeImmutable, completed_at: ?\DateTimeImmutable} $row */
    private static function isOpen(array $row): bool
    {
        return $row['cancelled_at'] === null && $row['completed_at'] === null;
    }
}
