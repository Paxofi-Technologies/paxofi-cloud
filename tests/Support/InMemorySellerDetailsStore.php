<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\SellerDetailsStore;

final class InMemorySellerDetailsStore implements SellerDetailsStore
{
    /** @var ?array{name: string, address: string, rc: string, tin: string, vat: string, email: string, updated_at: \DateTimeImmutable} */
    public ?array $row = null;
    public ?string $updatedBy = null;

    /** @param ?array{name: string, address: string, rc: string, tin: string, vat: string, email: string} $settings */
    public function __construct(?array $settings = null)
    {
        if ($settings !== null) {
            $this->row = $settings + ['updated_at' => new \DateTimeImmutable('2026-12-09T10:00:00Z')];
        }
    }

    public function current(): ?array
    {
        return $this->row;
    }

    public function save(array $settings, string $staffId, \DateTimeImmutable $now): void
    {
        $this->row = $settings + ['updated_at' => $now];
        $this->updatedBy = $staffId;
    }
}
