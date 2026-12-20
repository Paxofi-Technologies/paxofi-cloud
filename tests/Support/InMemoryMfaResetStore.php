<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\MfaResetStore;

/** Mirrors MysqlMfaResetStore in memory over the in-memory identity and MFA stores (integration tests prove the SQL). */
final class InMemoryMfaResetStore implements MfaResetStore
{
    /** @var array<string, array{id: string, identity_id: string, staff_id: string, checks: list<string>, reference: string, token_hash: string, created_at: \DateTimeImmutable, effective_at: \DateTimeImmutable, cancelled_at: ?\DateTimeImmutable, cancelled_by: ?string, completed_at: ?\DateTimeImmutable}> */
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

    public function hasOpenReset(string $identityId): bool
    {
        return $this->open($identityId) !== null;
    }

    public function schedule(string $id, string $identityId, string $staffId, array $checks, string $reference, string $cancelTokenHash, \DateTimeImmutable $now, \DateTimeImmutable $effectiveAt): void
    {
        $this->resets[$id] = [
            'id' => $id, 'identity_id' => $identityId, 'staff_id' => $staffId, 'checks' => $checks, 'reference' => $reference,
            'token_hash' => $cancelTokenHash, 'created_at' => $now, 'effective_at' => $effectiveAt,
            'cancelled_at' => null, 'cancelled_by' => null, 'completed_at' => null,
        ];
    }

    public function cancelByToken(string $cancelTokenHash, \DateTimeImmutable $now): ?array
    {
        foreach ($this->resets as $id => $row) {
            if ($row['token_hash'] === $cancelTokenHash && self::isOpen($row)) {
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
        return isset($this->resets[$id]) && self::isOpen($this->resets[$id]) ? $this->cancel($id, $cancelledBy, $now) : null;
    }

    public function openResetEffectiveAt(string $identityId): ?\DateTimeImmutable
    {
        $id = $this->open($identityId);

        return $id === null ? null : $this->resets[$id]['effective_at'];
    }

    public function completeDue(string $identityId, \DateTimeImmutable $now): ?string
    {
        $id = $this->open($identityId);
        if ($id === null || $this->resets[$id]['effective_at'] > $now) {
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
                    'checks' => $row['checks'],
                    'reference' => $row['reference'],
                    'created_at' => $row['created_at'],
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
            if ($row['identity_id'] === $identityId && self::isOpen($row)) {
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
