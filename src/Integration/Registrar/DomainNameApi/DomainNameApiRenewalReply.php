<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Domains\Sync\RegistrantVerification;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;

/**
 * The fixed classification of DomainNameAPI's answers to a renewal and to the
 * lookup that confirms one (THREAT-MODEL-PROVISIONING.md PV-153 to PV-155).
 * Only the status, `success`, `domainName`, `expirationDate` and `error.code`
 * are read; DomainNameAPI's message text is never read or kept.
 */
final class DomainNameApiRenewalReply
{
    /** Seen on OTE: renewing again within the renew period. */
    public const string RENEWED_RECENTLY = 'Dna.DomainService:Domain:10051';
    public const string DOMAIN_NOT_FOUND = 'Dna.DomainService:Domain:10007';
    /** From the vendor client's scenarios: the reseller balance is too low. */
    public const string BALANCE_LOW = 'Dna.DepositService:Deposit:10002';

    /** PV-153: DomainNameAPI's info dates carry no offset and are Turkey time (UTC+3, the OTE run). */
    private const string DEFAULT_OFFSET = '+03:00';
    private const string HANDLE = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/';
    private const string DATE = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})?$/';

    public static function ofRenew(ProviderResponse $response, RenewalRequest $request): JobOutcome
    {
        $status = $response->status;
        $body = self::json($response);
        $error = self::errorCode($body);
        if ($status >= 200 && $status <= 299) {
            if (($body['success'] ?? null) === false) {
                return JobOutcome::failed('registrar_refused');
            }
            $expiry = ($body['success'] ?? null) === true ? self::date($body['expirationDate'] ?? null) : null;

            return $expiry !== null && $request->confirmedBy($expiry)
                ? JobOutcome::succeeded()
                : JobOutcome::retryUncertain('renewal_unconfirmed');
        }

        return match (true) {
            $error === self::BALANCE_LOW => JobOutcome::needsStaff('registrar_balance_low'),
            $error === self::DOMAIN_NOT_FOUND, $status === 404 => JobOutcome::needsStaff('domain_not_at_registrar'),
            $error === self::RENEWED_RECENTLY => JobOutcome::failed('registrar_refused'),
            in_array($status, [400, 422], true) => JobOutcome::failed('registrar_refused'),
            default => self::common($status, 'registrar_error'),
        };
    }

    /** PV-302: a `domains/info` reply as a reading; the reply must name the domain and carry a readable expiry. */
    public static function reading(ProviderResponse $response, string $domain): DomainReading
    {
        $status = $response->status;
        $body = self::json($response);
        if ($status >= 200 && $status <= 299) {
            $name = $body['domainName'] ?? $body['name'] ?? null;
            $expiry = is_string($name) && strtolower($name) === $domain ? self::date($body['expirationDate'] ?? null) : null;

            return $expiry !== null ? DomainReading::found($expiry, self::registrantHandle($body ?? [])) : DomainReading::unknown(DomainReading::REGISTRAR_ERROR);
        }
        if ($status === 404 || self::errorCode($body) === self::DOMAIN_NOT_FOUND) {
            return DomainReading::notAtRegistrar();
        }

        return match (true) {
            in_array($status, [301, 302, 401, 403], true) => DomainReading::unknown(DomainReading::UNAUTHORISED),
            $status === 429 => DomainReading::unknown(DomainReading::RATE_LIMITED),
            default => DomainReading::unknown(DomainReading::REGISTRAR_ERROR),
        };
    }

    /**
     * PV-331: the handle of the one Registrant contact in a `domains/info`
     * reply, or null when there is not exactly one well-formed handle.
     *
     * @param array<array-key, mixed> $body
     */
    public static function registrantHandle(array $body): ?string
    {
        $contacts = $body['contacts'] ?? null;
        if (!is_array($contacts)) {
            return null;
        }
        $handles = [];
        foreach ($contacts as $contact) {
            if (is_array($contact) && is_string($contact['contactType'] ?? null) && strcasecmp($contact['contactType'], 'Registrant') === 0) {
                $handle = $contact['handle'] ?? null;
                $handles[] = is_string($handle) && preg_match(self::HANDLE, $handle) === 1 ? $handle : null;
            }
        }

        return count($handles) === 1 ? $handles[0] : null;
    }

    /**
     * PV-331: a `contacts/verification/check` reply. The newest Email row
     * decides; with none, or a row without a yes/no answer, it is unknown.
     */
    public static function verification(ProviderResponse $response): ?RegistrantVerification
    {
        if ($response->status < 200 || $response->status > 299) {
            return null;
        }
        $results = self::json($response)['results'] ?? null;
        if (!is_array($results)) {
            return null;
        }
        $newest = null;
        $newestAt = null;
        foreach ($results as $row) {
            if (!is_array($row) || !is_string($row['fieldType'] ?? null) || strcasecmp($row['fieldType'], 'Email') !== 0) {
                continue;
            }
            $created = self::date($row['createdDate'] ?? null);
            if ($created === null) {
                return null;
            }
            if ($newestAt === null || $created > $newestAt) {
                $newest = $row;
                $newestAt = $created;
            }
        }
        if ($newest === null || !is_bool($newest['isUserVerified'] ?? null)) {
            return null;
        }

        return $newest['isUserVerified']
            ? new RegistrantVerification(true, self::date($newest['userVerificationDate'] ?? null))
            : new RegistrantVerification(false, null);
    }

    /** PV-153: the only date shapes accepted; anything else is "no date". */
    public static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || preg_match(self::DATE, $value, $m) !== 1) {
            return null;
        }
        $fraction = substr(str_pad($m[2] ?? '', 6, '0'), 0, 6);
        $offset = ($m[3] ?? '') === '' ? self::DEFAULT_OFFSET : ($m[3] === 'Z' ? '+00:00' : $m[3]);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $m[1] . '.' . $fraction . $offset);
        if ($date === false || $date->format('Y-m-d\TH:i:s') !== $m[1]) {
            return null;
        }

        return $date->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function common(int $status, string $uncertain): JobOutcome
    {
        return match (true) {
            in_array($status, [301, 302, 401, 403], true) => JobOutcome::needsStaff('registrar_unauthorised'),
            $status === 429 => JobOutcome::retry('rate_limited'),
            default => JobOutcome::retryUncertain($uncertain),
        };
    }

    /** @return array<array-key, mixed>|null */
    private static function json(ProviderResponse $response): ?array
    {
        try {
            return $response->body === '' ? null : ExactJson::decode($response->body);
        } catch (MalformedProviderResponse) {
            return null;
        }
    }

    /** @param array<array-key, mixed>|null $body */
    private static function errorCode(?array $body): ?string
    {
        $error = $body['error'] ?? null;
        $code = is_array($error) ? ($error['code'] ?? null) : ($body['code'] ?? null);

        return is_string($code) ? $code : null;
    }
}
