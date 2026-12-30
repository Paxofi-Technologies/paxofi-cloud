<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

use PaxofiCloud\Application\Domains\Abuse\AbuseHoldView;
use PaxofiCloud\Application\Domains\Contacts\ContactChangeView;
use PaxofiCloud\Application\Domains\Dns\DnsEditPlan;
use PaxofiCloud\Application\Domains\Dns\OurNameServers;
use PaxofiCloud\Application\Domains\Dns\ZoneHolder;
use PaxofiCloud\Application\Domains\Existing\StaffLink;
use PaxofiCloud\Application\Domains\Verification\RegistrantVerificationView;
use PaxofiCloud\Application\Domains\NameServers\NameServerChangeView;
use PaxofiCloud\Application\Domains\NameServers\NameServerHosts;
use PaxofiCloud\Domain\Domains\RenewalWindow;
use PaxofiCloud\Domain\Domains\RestoreOffer;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/**
 * A registered domain with its current WHOIS privacy (PV-122) and whether it
 * can be changed (PV-113). `latest` is the newest change request of any state.
 */
final readonly class OwnedDomain implements ZoneHolder
{
    public const string EXISTING = 'existing';
    private const int EXPIRY_TOLERANCE_DAYS = 4;

    public function __construct(
        public string $id,
        public string $accountId,
        /** ED-16: null for a domain that was already in our registrar account. */
        public ?string $orderId,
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
        /** PV-305: the registrar's expiry, when a read found the domain in the last 72 hours. */
        public ?\DateTimeImmutable $registryExpiry = null,
        /** PV-306: the daily sync marked the domain gone at its registrar. */
        public bool $goneAtRegistrar = false,
        /** PV-336: the open abuse hold; the customer sees its category only (PV-339). */
        public ?AbuseHoldView $abuseHold = null,
        /** §4.38, PV-325: the newest registrant contact change; its state only, never the contact (PV-327). */
        public ?ContactChangeView $contactChange = null,
        /** PV-331: the registrant's email verification, where it is known or still matters. */
        public ?RegistrantVerificationView $verification = null,
        /** ED-16: it was already in our registrar account and never ordered here. */
        public bool $existing = false,
        /** ED-12: when staff linked it to this account; null when they did not. */
        public ?\DateTimeImmutable $staffLinkedAt = null,
        /** False while `privacy` is only our default: it was set outside PaxofiCloud (ED-13). */
        public bool $privacyKnown = true,
        /** PV-276: `lock` or `unlock`, the newest one that went through here; null when none has. */
        public ?string $lastLock = null,
        /** The lock change that is waiting, if any. */
        public ?string $pendingLock = null,
    ) {
    }

    /** What a staff alert about this domain names: its order, or the domain itself (ED-16). */
    public function alertSubject(): string
    {
        return $this->orderId ?? $this->id;
    }

    /** ED-12: unlocking, transfer codes and contact changes wait. */
    public function heldAfterLink(\DateTimeImmutable $now): bool
    {
        return StaffLink::holds($this->staffLinkedAt, $now);
    }

    /**
     * ED-14: whether the registrar agreed with our expiry in the last 72 hours.
     * A domain we already held may have been renewed by hand there, so a
     * renewal is sold only then; one ordered here does not need it.
     */
    public function expiryConfirmed(): bool
    {
        return !$this->existing || ($this->registryExpiry !== null
            && abs($this->registryExpiry->getTimestamp() - $this->expiresAt->getTimestamp()) <= self::EXPIRY_TOLERANCE_DAYS * 86400);
    }

    /**
     * PV-305: the expiry the renewal window, grace and redemption follow: the
     * earlier of ours and the registrar's recent one, so a customer is never
     * told late or allowed to renew late because of a stale date. Registrars
     * give a day, so only an earlier day counts, kept at our time of day.
     */
    public function windowExpiry(): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');
        $ours = $this->expiresAt->setTimezone($utc);
        $day = $this->registryExpiry?->setTimezone($utc)->format('Y-m-d');
        if ($day === null || $day >= $ours->format('Y-m-d')) {
            return $this->expiresAt;
        }

        return new \DateTimeImmutable($day . ' ' . $ours->format('H:i:s.u'), $utc);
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

    /**
     * PV-397: whether visitors are sent to our DNS servers for this domain, or
     * are about to be: its name servers, or a change to them that is waiting.
     * A simulated domain ordered here uses the simulated ones from the start.
     */
    public function usesOurNameServers(): bool
    {
        $change = $this->nameServerChange;

        return OurNameServers::anyIn($this->nameServers ?? [])
            || ($change !== null && $change->isOpen() && OurNameServers::anyIn($change->hosts))
            || ($this->simulated && !$this->existing && $this->nameServers === null);
    }

    public function zoneUnavailable(\DateTimeImmutable $now): ?string
    {
        if ($now >= RenewalWindow::graceEnds($this->expiresAt, $this->graceDays)) {
            return DnsEditPlan::EXPIRED;
        }

        return ($this->existing || !$this->simulated) && !$this->usesOurNameServers() ? DnsEditPlan::ELSEWHERE : null;
    }

    public function zoneAnswers(\DateTimeImmutable $now): bool
    {
        return $this->zoneUnavailable($now) === null && $this->usesOurNameServers();
    }

    /** @return array{id: string, name: string, expires_at: string, grace_ends_at: string, redemption_ends_at: string, registry_expires_at: ?string, gone_at_registrar: bool, suspended: ?string, contact_change: ?array{state: string, code: ?string, requested_at: string}, verification: ?array{state: string, confirm_by: ?string}, restore: array{renews_after_expiry: bool, requested_at: ?string}, renewal_order: ?array{order_id: string, order_number: string, invoice_number: string}, transfer_lock: array{state: 'locked'|'unlocked'|'unknown', pending: ?string}, privacy: string, privacy_known: bool, change: ?array{privacy: string, state: string, code: ?string, requested_at: string}, changeable: bool, unchangeable_reason: ?string, nameservers: array{current: ?list<string>, ours: bool, change: ?array{nameservers: list<string>, state: string, code: ?string, requested_at: string}, changeable: bool, unchangeable_reason: ?string}} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'expires_at' => $this->windowExpiry()->format(\DATE_ATOM),
            // PV-148: the client works out the state from these two dates.
            'grace_ends_at' => RenewalWindow::graceEnds($this->windowExpiry(), $this->graceDays)->format(\DATE_ATOM),
            // PV-227, PV-228: the redemption end, and what the page needs to offer a restore request.
            'redemption_ends_at' => RenewalWindow::redemptionEnds($this->windowExpiry(), $this->graceDays, $this->redemptionDays)->format(\DATE_ATOM),
            // PV-305: what the registrar holds, when it was read recently; PV-306: gone at the registrar.
            'registry_expires_at' => $this->registryExpiry?->format(\DATE_ATOM),
            'gone_at_registrar' => $this->goneAtRegistrar,
            // PV-339: on abuse hold, with its category; never the reason, the reporter or who placed it.
            'suspended' => $this->abuseHold?->category,
            // PV-325: the newest contact change's state; the contact itself is read on its own page (PV-327).
            'contact_change' => $this->contactChange?->toArray(),
            // PV-331: confirmed, waiting, or not confirmed after the 15 days; never the address.
            'verification' => $this->verification?->toArray(),
            'restore' => [
                'renews_after_expiry' => RestoreOffer::renewsAfterExpiry($this->registrar),
                'requested_at' => $this->restoreRequestedAt?->format(\DATE_ATOM),
            ],
            'renewal_order' => $this->openRenewal?->toArray(),
            // PV-276: for the switch on the list; the transfer page has the rest.
            'transfer_lock' => [
                'state' => match ($this->lastLock) {
                    'lock' => 'locked',
                    'unlock' => 'unlocked',
                    default => 'unknown',
                },
                'pending' => $this->pendingLock,
            ],
            'privacy' => $this->privacy->value,
            'privacy_known' => $this->privacyKnown,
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
                // PV-397: the DNS page says where the records are kept.
                'ours' => $this->usesOurNameServers(),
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
        // PV-305: staff also see the date we hold, which can be later than the one shown.
        // PV-339: and the open abuse hold in full.
        return $this->toArray() + [
            'registrar' => $this->registrar,
            'simulated' => $this->simulated,
            'our_expires_at' => $this->expiresAt->format(\DATE_ATOM),
            'abuse_hold' => $this->abuseHold?->toStaffArray(),
        ];
    }
}
