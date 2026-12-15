<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

use PaxofiCloud\Application\Domains\NameServers\NameServerChangeView;
use PaxofiCloud\Application\Domains\NameServers\NameServerHosts;
use PaxofiCloud\Domain\Domains\RenewalWindow;
use PaxofiCloud\Domain\Domains\RestoreOffer;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/**
 * A registered domain with its current WHOIS privacy (PV-122) and whether it
 * can be changed (PV-113). `latest` is the newest change request of any state.
 */
final readonly class OwnedDomain
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $orderId,
        public string $name,
        public string $registrar,
        public bool $simulated,
        public \DateTimeImmutable $expiresAt,
        public WhoisPrivacy $privacy,
        public ?string $unchangeable,
        public ?PrivacyChangeView $latest,
        /** DX-9, PV-142: the extension's grace days. */
        public int $graceDays = 30,
        /** PV-143: the open renewal order, if any. */
        public ?OpenRenewal $openRenewal = null,
        /**
         * PV-173: the hosts of the newest succeeded name server change; null when never changed here.
         *
         * @var list<string>|null
         */
        public ?array $nameServers = null,
        /** PV-173: the newest name server change of any state. */
        public ?NameServerChangeView $nameServerChange = null,
        /** PV-165: null when a name server change is offered for this domain's registrar. */
        public ?string $nameServersUnchangeable = NameServerHosts::UNAVAILABLE,
        /** DX-9, PV-227: the extension's redemption days. */
        public int $redemptionDays = RenewalWindow::DEFAULT_REDEMPTION_DAYS,
        /** PV-230: when a restore was asked for the current expiry; null when not asked. */
        public ?\DateTimeImmutable $restoreRequestedAt = null,
    ) {
    }

    public function tld(): string
    {
        $dot = strpos($this->name, '.');

        return $dot === false ? $this->name : substr($this->name, $dot + 1);
    }

    public function changeOpen(): bool
    {
        return $this->latest?->isOpen() ?? false;
    }

    public function nameServerChangeOpen(): bool
    {
        return $this->nameServerChange?->isOpen() ?? false;
    }

    /** @return array{id: string, name: string, expires_at: string, grace_ends_at: string, redemption_ends_at: string, restore: array{renews_after_expiry: bool, requested_at: ?string}, renewal_order: ?array{order_id: string, order_number: string, invoice_number: string}, privacy: string, change: ?array{privacy: string, state: string, code: ?string, requested_at: string}, changeable: bool, unchangeable_reason: ?string, nameservers: array{current: ?list<string>, change: ?array{nameservers: list<string>, state: string, code: ?string, requested_at: string}, changeable: bool, unchangeable_reason: ?string}} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'expires_at' => $this->expiresAt->format(\DATE_ATOM),
            // PV-148: the client works out the state from these two dates.
            'grace_ends_at' => RenewalWindow::graceEnds($this->expiresAt, $this->graceDays)->format(\DATE_ATOM),
            // PV-227, PV-228: the redemption end, and what the page needs to offer a restore request.
            'redemption_ends_at' => RenewalWindow::redemptionEnds($this->expiresAt, $this->graceDays, $this->redemptionDays)->format(\DATE_ATOM),
            'restore' => [
                'renews_after_expiry' => RestoreOffer::renewsAfterExpiry($this->registrar),
                'requested_at' => $this->restoreRequestedAt?->format(\DATE_ATOM),
            ],
            'renewal_order' => $this->openRenewal?->toArray(),
            'privacy' => $this->privacy->value,
            'change' => $this->latest === null ? null : [
                'privacy' => $this->latest->privacy->value,
                'state' => $this->latest->state->value,
                'code' => $this->latest->code,
                'requested_at' => $this->latest->requestedAt->format(\DATE_ATOM),
            ],
            'changeable' => $this->unchangeable === null,
            'unchangeable_reason' => $this->unchangeable,
            // PV-173: the client also hides the change once the grace period has ended (PV-165).
            'nameservers' => [
                'current' => $this->nameServers,
                'change' => $this->nameServerChange?->toArray(),
                'changeable' => $this->nameServersUnchangeable === null,
                'unchangeable_reason' => $this->nameServersUnchangeable,
            ],
        ];
    }

    /**
     * PV-123: the admin order page also sees the registrar, whether the domain is simulated and the last code.
     *
     * @return array<string, mixed>
     */
    public function toStaffArray(): array
    {
        return $this->toArray() + ['registrar' => $this->registrar, 'simulated' => $this->simulated];
    }
}
