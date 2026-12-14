<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Privacy;

use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * The fixed classification of a registrar's answer to a privacy change
 * (THREAT-MODEL-PROVISIONING.md PV-119). Setting a level twice costs nothing
 * and gives the same result (PV-118), so no outcome here is uncertain: a
 * retry simply sends the change again.
 */
final class PrivacyReply
{
    public static function ofStatus(int $status): JobOutcome
    {
        return match (true) {
            $status >= 200 && $status <= 299 => JobOutcome::succeeded(),
            in_array($status, [301, 302, 401, 403], true) => JobOutcome::needsStaff('registrar_unauthorised'),
            $status === 404 => JobOutcome::needsStaff('domain_not_at_registrar'),
            $status === 429 => JobOutcome::retry('rate_limited'),
            $status >= 400 && $status <= 499 => JobOutcome::needsStaff('privacy_refused'),
            default => JobOutcome::retry('provider_error'),
        };
    }

    public static function ofUnavailable(RegistrarUnavailable $e): JobOutcome
    {
        return match ($e->reason) {
            'credential_missing' => JobOutcome::needsStaff('credential_missing'),
            'credential_invalid' => JobOutcome::needsStaff('registrar_unauthorised'),
            default => JobOutcome::retry('transport'),
        };
    }

    public static function writesDisabled(): JobOutcome
    {
        return JobOutcome::needsStaff('writes_disabled');
    }
}
