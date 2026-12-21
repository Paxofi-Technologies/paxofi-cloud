<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Spaceship;

use PaxofiCloud\Application\Domains\Sync\DomainReader;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerChanger;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyChanger;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Registrar\Privacy\PrivacyReply;

/**
 * Domain registration at Spaceship (THREAT-MODEL-PROVISIONING.md §4.13,
 * PV-93 to PV-100). Three steps, each through the client's guarded call():
 * the name's own price class (premium names stop here, PV-94), one saved
 * contact (PV-95), then the asynchronous register call, whose 202 is only
 * "accepted": the lookup decides when the domain is ours (PV-97, PV-98).
 * It also changes a registered domain's privacy (PV-118 to PV-121), and
 * renews a domain from the expiry Spaceship holds (§4.22, PV-179 to PV-186).
 */
final readonly class SpaceshipRegistrar implements DomainRegistrar, DomainPrivacyChanger, DomainRenewer, DomainNameServerChanger, DomainReader
{
    private const string CONTACT_ID = '/^[A-Za-z0-9]{27,32}$/';
    /** PV-180: the statuses Spaceship renews; later ones need a restore we have not built. */
    private const array RENEWABLE = ['registered', 'grace1'];
    /** PV-182: ISO-8601 with a required offset, at most 27 characters. */
    private const string EXPIRATION_DATE = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/D';
    private const int EXPIRATION_DATE_MAX = 27;

    public function __construct(private SpaceshipClient $client)
    {
    }

    public function provider(): string
    {
        return SpaceshipClient::PROVIDER;
    }

    public function simulated(): bool
    {
        return false;
    }

    public function register(RegistrationRequest $request): JobOutcome
    {
        if ($request->registrant->postcode === '') {
            return JobOutcome::needsStaff('postcode_missing');
        }

        try {
            // PV-94: a read; nothing bought, so no answer here is uncertain.
            $standard = $this->standardPrice($request->domain);
            if ($standard instanceof JobOutcome) {
                return $standard;
            }

            // PV-95: a contact costs nothing, so its failures are never uncertain either.
            $contact = $this->client->call(SpaceshipOperation::ContactSave, null, self::contact($request->registrant));
            $contactId = self::read($contact)['contactId'] ?? null;
            if (!self::success($contact->status) || !is_string($contactId) || preg_match(self::CONTACT_ID, $contactId) !== 1) {
                return self::certainFailure($contact->status, 'registrant_invalid');
            }
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return self::unavailable($e, false);
        }

        try {
            $response = $this->client->call(SpaceshipOperation::DomainCreate, $request->domain, [
                'autoRenew' => false,
                'years' => $request->years,
                // PV-106, PV-111: free privacy, or public only because the customer's consent is stored on the line.
                'privacyProtection' => $request->privacy === WhoisPrivacy::Public
                    ? ['level' => 'public', 'userConsent' => true]
                    : ['level' => 'high', 'userConsent' => false],
                'contacts' => ['registrant' => $contactId, 'admin' => $contactId, 'tech' => $contactId, 'billing' => $contactId],
            ]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return self::unavailable($e, true);
        }
        $status = $response->status;

        // PV-97: accepted, not finished; from now on only the lookup decides.
        return match (true) {
            $status === 202 => JobOutcome::retryUncertain('registration_pending'),
            // PV-107: a refused privacy request stops for staff; it is never retried as public.
            in_array($status, [400, 422], true) && $request->privacy === WhoisPrivacy::Private && self::mentionsPrivacy($response->body) => JobOutcome::needsStaff('privacy_unavailable'),
            in_array($status, [400, 404, 422], true) => JobOutcome::failed('registrar_refused'),
            in_array($status, [301, 302, 401, 403], true) => JobOutcome::needsStaff('registrar_unauthorised'),
            $status === 429 => JobOutcome::retry('rate_limited'),
            default => JobOutcome::retryUncertain('registrar_error'),
        };
    }

    public function find(string $domain): JobOutcome
    {
        try {
            $response = $this->client->call(SpaceshipOperation::DomainInfo, $domain);
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retryUncertain('registration_unconfirmed');
        }
        if (in_array($response->status, [301, 302, 401, 403], true)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        $info = $response->status === 200 ? self::read($response) : [];
        $name = $info['name'] ?? null;
        if (!is_string($name) || strtolower($name) !== $domain) {
            return JobOutcome::retryUncertain('registration_unconfirmed');
        }

        // PV-98: only `registered` is ours; `creating` is still at the registry.
        return match ($info['lifecycleStatus'] ?? null) {
            'registered' => JobOutcome::succeeded(null),
            'creating' => JobOutcome::retryUncertain('registration_pending'),
            default => JobOutcome::retryUncertain('registration_unconfirmed'),
        };
    }

    /**
     * PV-180, PV-181, PV-183: read the domain first (a read buys nothing),
     * then one renew call from the expiry Spaceship holds.
     */
    public function renew(RenewalRequest $request): JobOutcome
    {
        try {
            $read = $this->client->call(SpaceshipOperation::DomainInfo, $request->domain);
        } catch (RegistrarUnavailable $e) {
            return self::unavailable($e, false);
        }
        $status = $read->status;
        if (!self::success($status)) {
            return match (true) {
                $status === 404 => JobOutcome::needsStaff('domain_not_at_registrar'),
                in_array($status, [301, 302, 401, 403], true) => JobOutcome::needsStaff('registrar_unauthorised'),
                $status === 429 => JobOutcome::retry('rate_limited'),
                default => JobOutcome::retry('registrar_error'),
            };
        }
        $info = self::read($read);
        $name = $info['name'] ?? null;
        $current = $info['expirationDate'] ?? null;
        $expiry = self::expirationDate($current);
        if (!is_string($name) || strtolower($name) !== $request->domain || !is_string($current) || $expiry === null) {
            return JobOutcome::retry('registrar_error');
        }
        if (!in_array($info['lifecycleStatus'] ?? null, self::RENEWABLE, true)) {
            // Nothing was sent, so the line is refunded.
            return JobOutcome::failed('registrar_refused');
        }
        if ($request->confirmedBy($expiry)) {
            // PV-180: renewed outside this job; never charged again or claimed as ours.
            return JobOutcome::needsStaff('renewed_elsewhere');
        }

        try {
            $response = $this->client->call(SpaceshipOperation::DomainRenew, $request->domain, [
                'years' => $request->years,
                'currentExpirationDate' => $current,
            ]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return self::unavailable($e, true);
        }
        $status = $response->status;

        return match (true) {
            // PV-183: accepted, not finished; only confirm decides.
            $status === 202 => JobOutcome::retryUncertain('renewal_processing'),
            self::success($status) => JobOutcome::retryUncertain('renewal_unconfirmed'),
            in_array($status, [400, 422], true) => JobOutcome::failed('registrar_refused'),
            $status === 404 => JobOutcome::needsStaff('domain_not_at_registrar'),
            in_array($status, [301, 302, 401, 403], true) => JobOutcome::needsStaff('registrar_unauthorised'),
            $status === 429 => JobOutcome::retry('rate_limited'),
            default => JobOutcome::retryUncertain('registrar_error'),
        };
    }

    /** PV-145, PV-184: reads the expiry Spaceship holds; never sends a renewal. */
    public function confirm(RenewalRequest $request): JobOutcome
    {
        return $this->readDomain($request->domain, $request->expiresBefore)->renewalOutcome($request);
    }

    /** PV-302: `GET /domains/{domain}`, read only. */
    public function readDomain(string $domain, \DateTimeImmutable $recordedExpiry): DomainReading
    {
        try {
            $response = $this->client->call(SpaceshipOperation::DomainInfo, $domain);
        } catch (RegistrarUnavailable $e) {
            return DomainReading::unknown($e->reason === 'credential_missing' ? DomainReading::CREDENTIAL_MISSING : DomainReading::REGISTRAR_ERROR);
        }
        $status = $response->status;
        if ($status === 404) {
            return DomainReading::notAtRegistrar();
        }
        if (in_array($status, [301, 302, 401, 403], true)) {
            return DomainReading::unknown(DomainReading::UNAUTHORISED);
        }
        if ($status === 429) {
            return DomainReading::unknown(DomainReading::RATE_LIMITED);
        }
        $info = self::success($status) ? self::read($response) : [];
        $name = $info['name'] ?? null;
        $expiry = self::expirationDate($info['expirationDate'] ?? null);

        return is_string($name) && strtolower($name) === $domain && $expiry !== null ? DomainReading::found($expiry) : DomainReading::unknown(DomainReading::REGISTRAR_ERROR);
    }

    /** PV-182: ISO-8601 with an offset and a real date and time; anything else is no date. */
    public static function expirationDate(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || strlen($value) > self::EXPIRATION_DATE_MAX || preg_match(self::EXPIRATION_DATE, $value, $m) !== 1) {
            return null;
        }
        [$year, $month, $day, $hour, $minute, $second] = [(int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6]];
        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }
        $offset = $m[7] === 'Z' ? '+00:00' : $m[7];
        if ((int) substr($offset, 1, 2) > 14 || (int) substr($offset, 4, 2) > 59) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP', sprintf('%04d-%02d-%02dT%02d:%02d:%02d%s', $year, $month, $day, $hour, $minute, $second, $offset));

        return $date === false ? null : $date;
    }

    /**
     * PV-120: `userConsent` is Spaceship's confirmation flag for any change; a
     * public change is only queued once the customer's consent is stored (PV-115).
     */
    public function changePrivacy(string $domain, WhoisPrivacy $privacy, ?string $contactEmail = null): JobOutcome
    {
        try {
            $response = $this->client->call(SpaceshipOperation::PrivacyPreference, $domain, [
                'privacyLevel' => $privacy === WhoisPrivacy::Public ? 'public' : 'high',
                'userConsent' => true,
            ]);
        } catch (RegistrarWritesDisabled) {
            return PrivacyReply::writesDisabled();
        } catch (RegistrarUnavailable $e) {
            return PrivacyReply::ofUnavailable($e);
        }

        return PrivacyReply::ofStatus($response->status);
    }

    /** PV-206, PV-207: a write, behind the DR-4 guard; only `custom` and the hosts are sent. */
    public function changeNameServers(string $domain, array $hosts): JobOutcome
    {
        try {
            $response = $this->client->call(SpaceshipOperation::DomainNameservers, $domain, ['provider' => 'custom', 'hosts' => $hosts]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return PrivacyReply::ofUnavailable($e);
        }
        $status = $response->status;

        // PV-207: only the status counts; Spaceship's problem text is never read.
        return match (true) {
            self::success($status) => JobOutcome::succeeded(),
            // Field validation: our name and body are checked, so it is one of the customer's hosts (R-41).
            $status === 422 => JobOutcome::failed('nameservers_refused'),
            $status === 400 => JobOutcome::needsStaff('registrar_refused'),
            in_array($status, [301, 302, 401, 403], true) => JobOutcome::needsStaff('registrar_unauthorised'),
            $status === 404 => JobOutcome::needsStaff('domain_not_at_registrar'),
            $status === 429 => JobOutcome::retry('rate_limited'),
            default => JobOutcome::retry('provider_error'),
        };
    }

    /**
     * PV-94: null when Spaceship says the name is standard-priced, otherwise
     * the outcome that stops the registration before any write.
     *
     * @throws RegistrarUnavailable
     */
    private function standardPrice(string $domain): ?JobOutcome
    {
        $response = $this->client->call(SpaceshipOperation::DomainPricing, $domain);
        if (!self::success($response->status)) {
            return self::certainFailure($response->status, 'registrar_error');
        }
        $pricing = self::read($response);
        $name = $pricing['domain'] ?? null;
        if (!is_string($name) || strtolower($name) !== $domain) {
            return JobOutcome::retry('registrar_error');
        }

        return ($pricing['priceClass'] ?? null) === 'standard' ? null : JobOutcome::needsStaff('premium_name');
    }

    /** PV-107: Spaceship's text is only looked at here, never kept. */
    private static function mentionsPrivacy(string $body): bool
    {
        return stripos(substr($body, 0, 4096), 'privacy') !== false;
    }

    /** A refusal of a call that bought nothing: never uncertain. */
    private static function certainFailure(int $status, string $refused): JobOutcome
    {
        return match (true) {
            in_array($status, [301, 302, 401, 403], true) => JobOutcome::needsStaff('registrar_unauthorised'),
            $status === 429 => JobOutcome::retry('rate_limited'),
            $refused === 'registrant_invalid' && in_array($status, [400, 422], true) => JobOutcome::needsStaff('registrant_invalid'),
            default => JobOutcome::retry('registrar_error'),
        };
    }

    private static function unavailable(RegistrarUnavailable $e, bool $afterRegisterSent): JobOutcome
    {
        return match ($e->reason) {
            'credential_missing' => JobOutcome::needsStaff('credential_missing'),
            // Refused before anything was sent.
            'credential_invalid' => JobOutcome::needsStaff('registrar_unauthorised'),
            default => $afterRegisterSent ? JobOutcome::retryUncertain('transport') : JobOutcome::retry('transport'),
        };
    }

    private static function success(int $status): bool
    {
        return $status >= 200 && $status <= 299;
    }

    /** @return array<array-key, mixed> the reply's JSON object, or nothing when it is unreadable */
    private static function read(ProviderResponse $response): array
    {
        try {
            return ExactJson::decode($response->body);
        } catch (MalformedProviderResponse) {
            return [];
        }
    }

    /** @return array<string, string> the invoice contact as Spaceship saves it (PV-95) */
    private static function contact(Registrant $r): array
    {
        $contact = [
            'firstName' => $r->firstName,
            'lastName' => $r->lastName,
            'email' => $r->email,
            'address1' => $r->address1,
            'city' => $r->city,
            'stateProvince' => $r->region,
            'postalCode' => $r->postcode,
            'country' => $r->country,
            'phone' => '+' . $r->phoneCountryCode . '.' . $r->phoneNumber,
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
