<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Domains\TransferOut\TransferCodeRead;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutStatus;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInStatus;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;

/**
 * The fixed classification of DomainNameAPI's answers to a transfer, a lock
 * change and the `domains/info` lookup that gives a transfer's state and the
 * transfer code (THREAT-MODEL-PROVISIONING.md PV-294 to PV-299). Only the
 * status, `success`, `domainName`/`name`, `status`, `expirationDate`,
 * `authCode`/`eppCode` and `error.code` are read; DomainNameAPI's message
 * text is never read or kept.
 */
final class DomainNameApiTransferReply
{
    /** The vendor client's DomainStatus enum, numeric code => label. */
    private const array STATUS_LABELS = [
        0 => 'Active',
        1 => 'WaitingForRegistration',
        3 => 'WaitingForIncomingTransfer',
        4 => 'TransferredOut',
        9 => 'ConfirmationEmailSend',
        11 => 'WaitingForOutgoingTransfer',
        15 => 'ModificationPending',
    ];
    /** PV-295: a transfer in that has not finished yet. */
    private const array TRANSFER_IN_PENDING = ['waitingforincomingtransfer', 'waitingforregistration', 'confirmationemailsend', 'modificationpending'];

    /** PV-294. */
    public static function ofTransfer(ProviderResponse $response): JobOutcome
    {
        $status = $response->status;
        $body = self::json($response);
        if ($status >= 200 && $status <= 299) {
            if ($body === null) {
                return JobOutcome::retryUncertain('reply_unreadable');
            }

            return ($body['success'] ?? null) === false ? self::refused($body) : JobOutcome::succeeded();
        }
        if (self::refusal($status, $body)) {
            return self::refused($body);
        }

        return self::common($status, true);
    }

    /** PV-296. */
    public static function ofLock(ProviderResponse $response): JobOutcome
    {
        $status = $response->status;
        $body = self::json($response);
        if ($status >= 200 && $status <= 299) {
            return ($body['success'] ?? null) === false ? JobOutcome::needsStaff('lock_refused') : JobOutcome::succeeded();
        }
        if (self::refusal($status, $body)) {
            return JobOutcome::needsStaff('lock_refused');
        }

        return self::common($status, false);
    }

    /** PV-295. */
    public static function transferInStatus(ProviderResponse $response, string $domain): TransferInStatus
    {
        $info = self::info($response, $domain);
        if ($info === null) {
            return TransferInStatus::notFound();
        }
        if ($info instanceof JobOutcome) {
            return TransferInStatus::problem($info);
        }
        $label = self::label($info['status'] ?? null);
        if ($label === 'active') {
            return TransferInStatus::completed(DomainNameApiRenewalReply::date($info['expirationDate'] ?? null));
        }
        if (in_array($label, self::TRANSFER_IN_PENDING, true)) {
            return TransferInStatus::pending();
        }

        return TransferInStatus::problem(JobOutcome::needsStaff('transfer_status_unknown'));
    }

    /** PV-298: only a plain "transferred out" is gone; not found is for staff. */
    public static function transferOutStatus(ProviderResponse $response, string $domain): TransferOutStatus
    {
        $info = self::info($response, $domain);
        if ($info === null || $info instanceof JobOutcome) {
            return TransferOutStatus::problem($info ?? JobOutcome::needsStaff('domain_not_at_registrar'));
        }

        return match (self::label($info['status'] ?? null)) {
            'waitingforoutgoingtransfer' => TransferOutStatus::pending(),
            'transferredout' => TransferOutStatus::gone(),
            default => TransferOutStatus::none(),
        };
    }

    /** PV-297: the code passes only through TransferCodeRead. */
    public static function authCode(ProviderResponse $response, string $domain): TransferCodeRead
    {
        $info = self::info($response, $domain);
        if ($info === null || $info instanceof JobOutcome) {
            return TransferCodeRead::problem($info ?? JobOutcome::needsStaff('domain_not_at_registrar'));
        }
        $code = $info['authCode'] ?? $info['eppCode'] ?? null;

        return is_string($code) ? TransferCodeRead::code($code) : TransferCodeRead::problem(JobOutcome::needsStaff('auth_code_unreadable'));
    }

    /**
     * The `domains/info` body for this domain, null when the registrar does
     * not hold it, or the outcome to report.
     *
     * @return array<array-key, mixed>|JobOutcome|null
     */
    private static function info(ProviderResponse $response, string $domain): array|JobOutcome|null
    {
        $status = $response->status;
        $body = self::json($response);
        if ($status === 404 || self::errorCode($body) === DomainNameApiRenewalReply::DOMAIN_NOT_FOUND) {
            return null;
        }
        if ($status < 200 || $status > 299) {
            return self::common($status, false);
        }
        $name = $body['domainName'] ?? $body['name'] ?? null;
        if ($body === null || ($body['success'] ?? null) === false || !is_string($name) || strtolower($name) !== $domain) {
            // PV-297: never read a state or a code from a record that does not name this domain.
            return JobOutcome::retry('reply_unreadable');
        }

        return $body;
    }

    /** The status label in lower case, from the label or the client's numeric code; '' when unreadable. */
    private static function label(mixed $status): string
    {
        if (is_string($status) && preg_match('/^[0-9]{1,3}$/', $status) === 1) {
            $status = self::STATUS_LABELS[(int) $status] ?? '';
        }
        if (is_int($status)) {
            $status = self::STATUS_LABELS[$status] ?? '';
        }

        return is_string($status) && preg_match('/^[A-Za-z]{1,40}$/', $status) === 1 ? strtolower($status) : '';
    }

    /**
     * A refusal of the request itself. Seen on OTE (20 Dec 2026): DomainNameAPI
     * answers a refused transfer (wrong code, no such domain) with 403 and its
     * own `Dna.` error code, while credential and address problems are 401. So
     * a 403 is a refusal only when it carries a `Dna.` code (PV-294, PV-296).
     *
     * @param array<array-key, mixed>|null $body
     */
    private static function refusal(int $status, ?array $body): bool
    {
        if (in_array($status, [400, 404, 409, 422], true)) {
            return true;
        }

        return $status === 403 && preg_match('/^Dna\.[A-Za-z]+:[A-Za-z]+:[0-9]{1,6}$/D', self::errorCode($body) ?? '') === 1;
    }

    /** @param array<array-key, mixed>|null $body */
    private static function refused(?array $body): JobOutcome
    {
        return self::errorCode($body) === DomainNameApiRenewalReply::BALANCE_LOW
            ? JobOutcome::needsStaff('registrar_balance_low')
            : JobOutcome::failed('registrar_refused');
    }

    /** 3xx/401/403 for staff, 429 a plain retry, anything else a retry (uncertain when a write may have landed). */
    private static function common(int $status, bool $write): JobOutcome
    {
        return match (true) {
            in_array($status, [301, 302, 401, 403], true) => JobOutcome::needsStaff('registrar_unauthorised'),
            $status === 429 => JobOutcome::retry('rate_limited'),
            $write => JobOutcome::retryUncertain('registrar_error'),
            default => JobOutcome::retry('registrar_error'),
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
