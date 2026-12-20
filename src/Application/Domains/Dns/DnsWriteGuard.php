<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;

/**
 * Stops every write to our DNS servers unless DNS writes are explicitly on
 * (ADR-003 rule 10, domain management DM-1). The same pattern as the
 * registrar write guard: writes happen only in production and only when
 * DNS_WRITES=enabled, so a real DNS adapter wired anywhere else, or switched
 * on by mistake, changes nothing and leaves an audit entry.
 *
 * Adapters call allows() before building any HTTP request and return the
 * fixed outcome code writes_disabled when it says no.
 */
final readonly class DnsWriteGuard
{
    /** OS-3, OS-4: the deploy setting is the ceiling; when a switch reader is given, the console switch must be on too. */
    public function __construct(private bool $writesEnabled, private AuditTrail $audit, private ?SwitchReader $switches = null)
    {
    }

    private function switchedOn(): bool
    {
        return $this->switches === null || $this->switches->isOn(OperatingSwitch::DnsWrites);
    }

    /**
     * Writes are on only when the setting says "enabled" **and** this is
     * production; any other value, or any other environment, means off.
     */
    public static function writesEnabled(string $setting, string $appEnv): bool
    {
        return $setting === 'enabled' && $appEnv === 'production';
    }

    /** True when the write may go ahead; otherwise records dns.write_refused and returns false. */
    public function allows(DnsWriteAction $action, string $provider): bool
    {
        if ($this->writesEnabled && $this->switchedOn()) {
            return true;
        }
        $this->audit->record(AuditEventType::DNS_WRITE_REFUSED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), details: [
            'provider' => $provider,
            'action' => $action->value,
        ]);

        return false;
    }
}
