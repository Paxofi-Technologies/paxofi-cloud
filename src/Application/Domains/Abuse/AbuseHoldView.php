<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Abuse;

/**
 * An open abuse hold on a domain (THREAT-MODEL-PROVISIONING.md PV-336 to
 * PV-339). The customer sees the category only; the reason and who placed
 * it are for staff.
 */
final readonly class AbuseHoldView
{
    /** PV-339: the categories a hold can carry, shown to the customer in plain words. */
    public const array CATEGORIES = ['phishing', 'malware', 'botnet', 'spam', 'illegal_content', 'fraud', 'other'];

    public function __construct(
        public string $id,
        public string $category,
        public string $reason,
        public string $placedBy,
        public \DateTimeImmutable $placedAt,
        public ?string $registrarHoldBy = null,
        public ?\DateTimeImmutable $registrarHoldAt = null,
    ) {
    }

    /** @return array{id: string, category: string, reason: string, placed_by: string, placed_at: string, registrar_hold_by: ?string, registrar_hold_at: ?string} */
    public function toStaffArray(): array
    {
        return [
            'id' => $this->id,
            'category' => $this->category,
            'reason' => $this->reason,
            'placed_by' => $this->placedBy,
            'placed_at' => $this->placedAt->format(\DATE_ATOM),
            'registrar_hold_by' => $this->registrarHoldBy,
            'registrar_hold_at' => $this->registrarHoldAt?->format(\DATE_ATOM),
        ];
    }
}
