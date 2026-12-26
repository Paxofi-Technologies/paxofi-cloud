<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\RateLimiter;

/** The fresh code every hosting change needs, at most 10 tries per 15 minutes: setting up a few plans takes more than the usual 5 (HO-26). */
final readonly class HostingStepUp
{
    private const int ATTEMPTS = 10;
    private const int WINDOW = 900;

    /** @param \Closure(string, string, ClientContext): bool $verifyCode staff ID, authenticator or recovery code, client (§6.28) */
    public function __construct(private RateLimiter $limiter, private \Closure $verifyCode, private AuditTrail $audit)
    {
    }

    /** @throws HostingChangeRefused */
    public function verify(string $staffId, mixed $code, ClientContext $client): void
    {
        $retry = $this->limiter->hit('staff:hosting:' . $staffId, self::ATTEMPTS, self::WINDOW);
        if ($retry > 0) {
            throw new HostingChangeRefused(HostingChangeRefused::THROTTLED, $retry);
        }
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            $this->audit->record(AuditEventType::HOSTING_CHANGE_REFUSED, AuditEvent::FAILURE, $client, details: ['actor' => $staffId, 'reason' => HostingChangeRefused::STEP_UP]);

            throw new HostingChangeRefused(HostingChangeRefused::STEP_UP);
        }
    }
}
