<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\HostingDomainStore;
use PaxofiCloud\Application\Hosting\HostingDomainProof;

final class InMemoryHostingDomains implements HostingDomainStore
{
    /** @var array<string, list<string>> by account */
    public array $owned = [];
    /** @var list<string> */
    public array $hosted = [];
    /** @var array<string, HostingDomainProof> by id */
    public array $proofs = [];

    public function owned(string $accountId, \DateTimeImmutable $now): array
    {
        return $this->owned[$accountId] ?? [];
    }

    public function hosted(string $domain, string $accountId): bool
    {
        return in_array($domain, $this->hosted, true);
    }

    public function proof(string $accountId, string $domain): ?HostingDomainProof
    {
        foreach ($this->proofs as $proof) {
            if ($proof->accountId === $accountId && $proof->domain === $domain) {
                return $proof;
            }
        }

        return null;
    }

    public function countProofs(string $accountId): int
    {
        return count(array_filter($this->proofs, static fn (HostingDomainProof $p): bool => $p->accountId === $accountId));
    }

    public function addProof(HostingDomainProof $proof, \DateTimeImmutable $at): void
    {
        if ($this->proof($proof->accountId, $proof->domain) === null) {
            $this->proofs[$proof->id] = $proof;
        }
    }

    public function requestCheck(string $proofId, \DateTimeImmutable $at): void
    {
        $p = $this->proofs[$proofId];
        $this->proofs[$proofId] = new HostingDomainProof($p->id, $p->accountId, $p->domain, $p->token, $at, $p->checkedAt, $p->lastCode, $p->verifiedAt);
    }

    public function dueProofs(int $limit): array
    {
        return array_slice(array_values(array_filter($this->proofs, static fn (HostingDomainProof $p): bool => $p->checkRequestedAt !== null)), 0, $limit);
    }

    public function recordCheck(string $proofId, string $code, \DateTimeImmutable $at): void
    {
        $p = $this->proofs[$proofId];
        $verified = match ($code) {
            HostingDomainProof::VERIFIED => $at,
            HostingDomainProof::MISSING => null,
            default => $p->verifiedAt,
        };
        $this->proofs[$proofId] = new HostingDomainProof($p->id, $p->accountId, $p->domain, $p->token, null, $at, $code, $verified);
    }
}
