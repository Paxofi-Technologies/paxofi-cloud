<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Dynadot;

use PaxofiCloud\Application\Domains\Sync\DomainReader;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerChanger;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyChanger;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Registrar\Privacy\PrivacyReply;

/**
 * Domain registration at Dynadot (THREAT-MODEL-PROVISIONING.md §4.12,
 * PV-85 to PV-91): the RESTful `register` and `domain_info` commands through
 * the client's guarded, signed call(). Dynadot publishes each command's error
 * codes, so a 400 is a clean refusal; a 409 can mean the domain is already
 * ours, so it is uncertain and only the lookup decides (PV-90). No premium,
 * coupon or reseller parameters are ever sent (PV-87). Privacy is changed
 * with `set_privacy` (§4.16, PV-128 to PV-131). A domain is renewed with
 * `renew` from the expiry year Dynadot holds (§4.23, PV-187 to PV-194).
 * Name servers are set with `set_nameserver` (§4.25, PV-204, PV-205).
 */
final readonly class DynadotRegistrar implements DomainRegistrar, DomainPrivacyChanger, DomainRenewer, DomainNameServerChanger, DomainReader
{
    private const array CONTACTS = ['registrant_contact', 'admin_contact', 'tech_contact', 'billing_contact'];
    /** PV-189: Unix milliseconds for 2000-01-01 and 2200-01-01 UTC. */
    private const int EXPIRY_MIN_MS = 946_684_800_000;
    private const int EXPIRY_MAX_MS = 7_258_118_400_000;

    public function __construct(private DynadotClient $client)
    {
    }

    public function provider(): string
    {
        return DynadotClient::PROVIDER;
    }

    public function simulated(): bool
    {
        return false;
    }

    public function register(RegistrationRequest $request): JobOutcome
    {
        // PV-88: Dynadot requires a postcode; nothing is invented.
        if ($request->registrant->postcode === '') {
            return JobOutcome::needsStaff('postcode_missing');
        }
        $domain = ['duration' => $request->years];
        foreach (self::CONTACTS as $block) {
            $domain[$block] = self::contact($request->registrant);
        }
        if ($request->nameServers !== []) {
            $domain['name_server_list'] = $request->nameServers;
        }
        // PV-106: `full` is Dynadot's free privacy; `partial` is never used.
        $domain['privacy'] = $request->privacy === WhoisPrivacy::Public ? 'off' : 'full';
        // PV-87: charged in USD like our cost snapshot; never a premium price.
        $body = ['domain' => $domain, 'currency' => 'usd', 'register_premium' => false];

        try {
            $response = $this->client->call(DynadotOperation::Register, $request->domain, $body);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return match ($e->reason) {
                'credential_missing' => JobOutcome::needsStaff('credential_missing'),
                // Refused before anything was sent.
                'credential_invalid' => JobOutcome::needsStaff('registrar_unauthorised'),
                default => JobOutcome::retryUncertain('transport'),
            };
        }
        if (in_array($response->status, [301, 302], true)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        $document = self::document($response);
        $code = self::code($response, $document);

        return match (true) {
            in_array($code, [401, 403, 404], true) => JobOutcome::needsStaff('registrar_unauthorised'),
            $code === 402 => JobOutcome::needsStaff('registrar_balance_low'),
            // PV-107: "not allowed to set full privacy" stops for staff; it is never retried as public.
            $code === 400 && $request->privacy === WhoisPrivacy::Private && stripos(substr($response->body, 0, 4096), 'privacy') !== false => JobOutcome::needsStaff('privacy_unavailable'),
            $code === 400 => JobOutcome::failed('registrar_refused'),
            $code === 429 => JobOutcome::retry('rate_limited'),
            $code === 200 && self::success($response->status) => self::registered($document, $request->domain),
            // PV-90: 409 (it may already be ours), 5xx and anything else are uncertain.
            default => JobOutcome::retryUncertain('registrar_error'),
        };
    }

    public function find(string $domain): JobOutcome
    {
        try {
            $response = $this->client->call(DynadotOperation::DomainInfo, $domain);
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retryUncertain('registration_unconfirmed');
        }
        $document = self::document($response);
        $code = self::code($response, $document);
        if (in_array($response->status, [301, 302], true) || in_array($code, [401, 403], true)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        // PV-91: ours only when Dynadot names our domain and says it is active.
        $data = $document['data'] ?? null;
        $info = is_array($data) ? ($data['domain_info'] ?? null) : null;
        if ($code === 200 && self::success($response->status) && is_array($info)
            && is_string($info['domain_name'] ?? null) && strtolower($info['domain_name']) === $domain
            && ($info['status'] ?? null) === 'active') {
            return JobOutcome::succeeded(null);
        }

        return JobOutcome::retryUncertain('registration_unconfirmed');
    }

    /**
     * PV-187, PV-188, PV-190: read the domain first (a read buys nothing),
     * then one renew call from the expiry year Dynadot holds.
     */
    public function renew(RenewalRequest $request): JobOutcome
    {
        try {
            $read = $this->client->call(DynadotOperation::DomainInfo, $request->domain);
        } catch (RegistrarUnavailable $e) {
            return match ($e->reason) {
                'credential_missing' => JobOutcome::needsStaff('credential_missing'),
                'credential_invalid' => JobOutcome::needsStaff('registrar_unauthorised'),
                default => JobOutcome::retry('transport'),
            };
        }
        $document = self::document($read);
        $code = self::replyCode($read, $document);
        if (in_array($read->status, [301, 302], true) || in_array($code, [401, 403], true)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        if ($code === 404) {
            return JobOutcome::needsStaff('domain_not_at_registrar');
        }
        if ($code === 429) {
            return JobOutcome::retry('rate_limited');
        }
        $info = $code === 200 && self::success($read->status) ? self::domainInfo($document, $request->domain) : null;
        $expiry = $info === null ? null : self::expirationDate($info['expiration_date'] ?? null);
        if ($info === null || $expiry === null) {
            return JobOutcome::retry('registrar_error');
        }
        if (($info['status'] ?? null) !== 'active') {
            // Nothing was sent, so the line is refunded.
            return JobOutcome::failed('registrar_refused');
        }
        if ($request->confirmedBy($expiry)) {
            // PV-188: renewed outside this job; never charged again or claimed as ours.
            return JobOutcome::needsStaff('renewed_elsewhere');
        }

        try {
            $response = $this->client->call(DynadotOperation::Renew, $request->domain, [
                'duration' => $request->years,
                'year' => (int) $expiry->format('Y'),
                'currency' => 'usd',
                'no_renew_if_late_renew_fee_needed' => true,
            ]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return match ($e->reason) {
                'credential_missing' => JobOutcome::needsStaff('credential_missing'),
                'credential_invalid' => JobOutcome::needsStaff('registrar_unauthorised'),
                default => JobOutcome::retryUncertain('transport'),
            };
        }
        if (in_array($response->status, [301, 302], true)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        $document = self::document($response);
        $code = self::replyCode($response, $document);

        // PV-190: Dynadot's own codes; the message is never read.
        return match (true) {
            $code === 200 && self::success($response->status) => self::renewed($document, $request),
            $code === 400 => JobOutcome::failed('registrar_refused'),
            $code === 401 => JobOutcome::needsStaff('registrar_unauthorised'),
            $code === 402 => JobOutcome::needsStaff('registrar_balance_low'),
            $code === 403 => JobOutcome::needsStaff('registrar_refused'),
            $code === 404 => JobOutcome::needsStaff('domain_not_at_registrar'),
            $code === 429 => JobOutcome::retry('rate_limited'),
            // 409 ("Order exists already"), 5xx and anything else may follow an order.
            default => JobOutcome::retryUncertain('registrar_error'),
        };
    }

    /** PV-145, PV-191: reads the expiry Dynadot holds; never sends a renewal. */
    public function confirm(RenewalRequest $request): JobOutcome
    {
        return $this->readDomain($request->domain, $request->expiresBefore)->renewalOutcome($request);
    }

    /** PV-302: `GET /domains/{domain}`, read only. */
    public function readDomain(string $domain, \DateTimeImmutable $recordedExpiry): DomainReading
    {
        try {
            $response = $this->client->call(DynadotOperation::DomainInfo, $domain);
        } catch (RegistrarUnavailable $e) {
            return DomainReading::unknown($e->reason === 'credential_missing' ? DomainReading::CREDENTIAL_MISSING : DomainReading::REGISTRAR_ERROR);
        }
        $document = self::document($response);
        $code = self::replyCode($response, $document);
        if (in_array($response->status, [301, 302], true) || in_array($code, [401, 403], true)) {
            return DomainReading::unknown(DomainReading::UNAUTHORISED);
        }
        if ($code === 404) {
            return DomainReading::notAtRegistrar();
        }
        if ($code === 429) {
            return DomainReading::unknown(DomainReading::RATE_LIMITED);
        }
        $info = $code === 200 && self::success($response->status) ? self::domainInfo($document, $domain) : null;
        $expiry = $info === null ? null : self::expirationDate($info['expiration_date'] ?? null);

        return $expiry !== null ? DomainReading::found($expiry) : DomainReading::unknown(DomainReading::REGISTRAR_ERROR);
    }

    /** PV-189: Unix milliseconds as an integer or a string of digits, within 2000 to 2200; anything else is no date. */
    public static function expirationDate(mixed $value): ?\DateTimeImmutable
    {
        if (is_string($value) && preg_match('/^[1-9][0-9]{11,12}$/D', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < self::EXPIRY_MIN_MS || $value >= self::EXPIRY_MAX_MS) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('U', (string) intdiv($value, 1000), new \DateTimeZone('UTC'));

        return $date === false ? null : $date;
    }

    public function changePrivacy(string $domain, WhoisPrivacy $privacy, ?string $contactEmail = null): JobOutcome
    {
        try {
            // PV-128: `full` is the free privacy; `partial` is never sent.
            $response = $this->client->call(DynadotOperation::Privacy, $domain, ['privacy_level' => $privacy === WhoisPrivacy::Public ? 'off' : 'full']);
        } catch (RegistrarWritesDisabled) {
            return PrivacyReply::writesDisabled();
        } catch (RegistrarUnavailable $e) {
            return PrivacyReply::ofUnavailable($e);
        }
        if (in_array($response->status, [301, 302], true)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        $document = self::document($response);
        $code = self::code($response, $document);

        // PV-129: Dynadot's own codes; the message is never read.
        return match (true) {
            $code === 200 && self::success($response->status) && $document !== null => JobOutcome::succeeded(),
            $code === 401 => JobOutcome::needsStaff('registrar_unauthorised'),
            // At Dynadot a 403 means this domain may not have that privacy (PV-T82).
            $code === 400, $code === 403 => JobOutcome::needsStaff('privacy_refused'),
            $code === 404 => JobOutcome::needsStaff('domain_not_at_registrar'),
            $code === 429 => JobOutcome::retry('rate_limited'),
            // 409 includes "try again later"; 5xx and anything unreadable are retried (PV-118 ends them at staff).
            default => JobOutcome::retry('provider_error'),
        };
    }

    /** PV-204, PV-205: a write, behind the DR-4 guard; only the hosts are sent. */
    public function changeNameServers(string $domain, array $hosts): JobOutcome
    {
        try {
            $response = $this->client->call(DynadotOperation::NameServers, $domain, ['nameserver_list' => $hosts]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return match ($e->reason) {
                'credential_missing' => JobOutcome::needsStaff('credential_missing'),
                'credential_invalid' => JobOutcome::needsStaff('registrar_unauthorised'),
                default => JobOutcome::retry('transport'),
            };
        }
        if (in_array($response->status, [301, 302], true)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        $document = self::document($response);
        $code = self::replyCode($response, $document);

        // PV-205: Dynadot's own codes; the message is never read.
        return match (true) {
            $code === 200 && self::success($response->status) && in_array($document['code'] ?? null, [200, '200'], true) => JobOutcome::succeeded(),
            // Every listed 400 is about the hosts; the name and the body shape are ours.
            $code === 400 => JobOutcome::failed('nameservers_refused'),
            $code === 401 => JobOutcome::needsStaff('registrar_unauthorised'),
            $code === 403 => JobOutcome::needsStaff('registrar_refused'),
            $code === 404 => JobOutcome::needsStaff('domain_not_at_registrar'),
            $code === 429 => JobOutcome::retry('rate_limited'),
            // 409 is "try again later"; 5xx and anything unreadable are retried (PV-170 ends them at staff).
            default => JobOutcome::retry('provider_error'),
        };
    }

    /** @param array<array-key, mixed>|null $document */
    private static function registered(?array $document, string $domain): JobOutcome
    {
        if ($document === null) {
            return JobOutcome::retryUncertain('reply_unreadable');
        }
        $data = $document['data'] ?? null;
        $name = is_array($data) ? ($data['domain_name'] ?? null) : null;
        // PV-89: Dynadot returns no domain ID, so no reference is kept.
        if (is_string($name) && strtolower($name) === $domain) {
            return JobOutcome::succeeded(null);
        }

        return JobOutcome::retryUncertain('registration_unconfirmed');
    }

    /**
     * PV-190: a 200 is a success only with an expiry that shows this renewal.
     *
     * @param array<array-key, mixed>|null $document
     */
    private static function renewed(?array $document, RenewalRequest $request): JobOutcome
    {
        $data = $document === null ? null : ($document['data'] ?? null);
        $expiry = is_array($data) ? self::expirationDate($data['expiration_date'] ?? null) : null;

        return $expiry !== null && $request->confirmedBy($expiry) ? JobOutcome::succeeded() : JobOutcome::retryUncertain('renewal_unconfirmed');
    }

    /**
     * `data.domain_info` when it names our domain, otherwise null.
     *
     * @param array<array-key, mixed>|null $document
     * @return array<array-key, mixed>|null
     */
    private static function domainInfo(?array $document, string $domain): ?array
    {
        $data = $document === null ? null : ($document['data'] ?? null);
        $info = is_array($data) ? ($data['domain_info'] ?? null) : null;
        if (!is_array($info) || !is_string($info['domain_name'] ?? null) || strtolower($info['domain_name']) !== $domain) {
            return null;
        }

        return $info;
    }

    private static function success(int $status): bool
    {
        return $status >= 200 && $status <= 299;
    }

    /** @return array<array-key, mixed>|null */
    private static function document(ProviderResponse $response): ?array
    {
        try {
            return ExactJson::decode($response->body);
        } catch (MalformedProviderResponse) {
            return null;
        }
    }

    /**
     * PV-90: the body's own `code` counts when it is a plain status number;
     * otherwise the HTTP status does. The message is never read.
     *
     * @param array<array-key, mixed>|null $document
     */
    private static function code(ProviderResponse $response, ?array $document): int
    {
        $code = $document['code'] ?? null;

        return is_string($code) && preg_match('/^[1-5][0-9]{2}$/', $code) === 1 ? (int) $code : $response->status;
    }

    /**
     * PV-190, PV-205: an HTTP error status counts as it is. Inside a 2xx, the body's
     * own `code`, which Dynadot's v2 documentation gives as a number, counts
     * when it is a status number, as an integer or as digits. The message is
     * never read.
     *
     * @param array<array-key, mixed>|null $document
     */
    private static function replyCode(ProviderResponse $response, ?array $document): int
    {
        if (!self::success($response->status)) {
            return $response->status;
        }
        $code = $document['code'] ?? null;
        if (is_int($code) && $code >= 100 && $code <= 599) {
            return $code;
        }

        return self::code($response, $document);
    }

    /** @return array<string, string> one inline contact (PV-87) */
    private static function contact(Registrant $r): array
    {
        $contact = [
            'name' => $r->firstName === $r->lastName ? $r->firstName : $r->firstName . ' ' . $r->lastName,
            'email' => $r->email,
            'phone_cc' => $r->phoneCountryCode,
            'phone_number' => $r->phoneNumber,
            'address1' => $r->address1,
            'city' => $r->city,
            'state' => $r->region,
            'zip' => $r->postcode,
            'country' => $r->country,
        ];
        if ($r->company !== null) {
            $contact['organization'] = $r->company;
        }
        if ($r->address2 !== null) {
            $contact['address2'] = $r->address2;
        }

        return $contact;
    }
}
