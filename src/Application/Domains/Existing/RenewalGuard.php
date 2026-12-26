<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;

/**
 * Keeps Paxofi from paying a registrar for a renewal no customer paid for
 * (THREAT-MODEL-EXISTING-DOMAINS.md section 11). It turns the registrar's own
 * automatic renewal off for customers' domains, and tells staff about a
 * renewal that no paid order explains. A domain without a customer is only
 * changed when staff ask (E-12).
 */
final class RenewalGuard implements ExistingDomainWork
{
    private const int RETRY_HOURS = 6;
    private const int DECIDE_EVERY_SECONDS = 900;

    private ?\DateTimeImmutable $decideAt = null;
    /** @var array<string, RegistrarRenewalSetting> */
    private readonly array $settings;

    /**
     * @param list<RegistrarRenewalSetting> $settings
     * @param \Closure(): bool $writesOn whether real registrars may be changed now (OS-3, OS-4)
     * @param \Closure(array{id: string, registrar: string, name: string, expires_before: \DateTimeImmutable, expires_at: \DateTimeImmutable}): void $tell staff
     */
    public function __construct(
        private readonly RenewalGuardStore $store,
        array $settings,
        private readonly ProviderCircuit $circuit,
        private readonly \Closure $writesOn,
        private readonly \Closure $tell,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        string $appEnv,
    ) {
        $byProvider = [];
        foreach ($settings as $setting) {
            // ED-5: a made-up answer never counts in production, and a real domain is never changed from a test site.
            if ($setting->simulated() === ($appEnv === 'production')) {
                throw new \LogicException('Real registrar settings are changed in production only, simulated ones never there.');
            }
            $byProvider[$setting->provider()] = $setting;
        }
        $this->settings = $byProvider;
    }

    public function runOnce(): int
    {
        $now = $this->clock->now();
        if ($this->decideAt === null || $this->decideAt <= $now) {
            $this->decideAt = $now->modify('+' . self::DECIDE_EVERY_SECONDS . ' seconds');
            foreach ($this->store->decide($now) as $unpaid) {
                $this->audit->record(AuditEventType::REGISTRAR_RENEWAL_UNPAID, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), details: ['renewal' => $unpaid['id'], 'registrar' => $unpaid['registrar']]);
                ($this->tell)($unpaid);
            }
        }
        $on = null;
        $open = array_values(array_filter(array_keys($this->settings), function (string $registrar) use (&$on): bool {
            return ($this->settings[$registrar]->simulated() || ($on ??= ($this->writesOn)())) && $this->circuit->wait($registrar) === 0;
        }));
        $entry = $open === [] ? null : $this->store->due($open, $now);
        if ($entry === null) {
            return 0;
        }
        try {
            $code = $this->settings[$entry['registrar']]->turnOff($entry['name']) ? null : 'still_on';
        } catch (RegistrarListFailed $e) {
            $code = $e->reason;
        } catch (RegistrarWritesDisabled) {
            // Turned off between the check and the call: nothing was sent, and it is tried again once it is on.
            return 0;
        }
        if ($code === null) {
            $this->store->turnedOff($entry['id']);
        } else {
            $this->store->notTurnedOff($entry['id'], $code, $now->modify('+' . self::RETRY_HOURS . ' hours'));
        }
        $details = ['entry' => $entry['id'], 'registrar' => $entry['registrar'], 'why' => $entry['asked_by'] === null ? 'customer' : 'staff'];
        $this->audit->record(
            AuditEventType::REGISTRAR_RENEWAL_TURNED_OFF,
            $code === null ? AuditEvent::SUCCESS : AuditEvent::FAILURE,
            ClientContext::ip('0.0.0.0'),
            details: $details + ($entry['asked_by'] === null ? [] : ['actor' => $entry['asked_by']]) + ($code === null ? [] : ['reason' => $code]),
        );

        return 1;
    }
}
