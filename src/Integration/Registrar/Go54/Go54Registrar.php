<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Domains\Sync\DomainReader;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerChanger;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;

/**
 * Domain registration at go54 (THREAT-MODEL-PROVISIONING.md PV-15, PV-21,
 * PV-24, PV-57 to PV-59). The fields are those of go54's documented register
 * action plus the few its WHMCS module adds; its replies are undocumented
 * (R-3), so a register reply that looks fine is confirmed with the approved
 * domain sync before the job succeeds. Only the status and the `error`,
 * `active` and `expirydate` fields are read. A domain is renewed with the
 * approved renew action, checked by the same sync before and after
 * (§4.24, PV-195 to PV-202). Name servers are set with the approved update
 * call (§4.26, PV-214, PV-215).
 */
final readonly class Go54Registrar implements DomainRegistrar, DomainRenewer, DomainNameServerChanger, DomainReader
{
    /** serialize([]) base64-encoded: "no extra registry fields", as the module sends them. */
    private const string NO_DOMAIN_FIELDS = 'YTowOnt9';
    /** PV-106, PV-112, PV-195: no add-on is ever ordered or renewed; go54 ID protection is paid (R-23). */
    private const array NO_ADDONS = ['addons[dnsmanagement]' => '0', 'addons[emailforwarding]' => '0', 'addons[idprotection]' => '0'];

    public function __construct(private Go54Client $client)
    {
    }

    public function provider(): string
    {
        return Go54Client::PROVIDER;
    }

    public function simulated(): bool
    {
        return false;
    }

    public function register(RegistrationRequest $request): JobOutcome
    {
        try {
            $response = $this->client->call(Go54Operation::Register, null, self::form($request));
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable) {
            return JobOutcome::needsStaff('credential_missing');
        } catch (TransportFailure) {
            return JobOutcome::retryUncertain('transport');
        }
        $status = $response->status;
        if ($status === 401 || $status === 403) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        if ($status === 429) {
            return JobOutcome::retry('rate_limited');
        }
        $body = self::json($response);
        if ($body !== null && $status >= 200 && $status <= 499 && is_string($body['error'] ?? null)) {
            return JobOutcome::failed('registrar_refused');
        }
        if ($status < 200 || $status > 299) {
            return JobOutcome::retryUncertain('registrar_error');
        }
        if ($body === null || array_is_list($body)) {
            return JobOutcome::retryUncertain('reply_unreadable');
        }

        // An accepted-looking reply is only believed once the domain is in our account.
        return $this->find($request->domain);
    }

    public function find(string $domain): JobOutcome
    {
        try {
            $response = $this->client->call(Go54Operation::DomainSync, $domain, ['domain' => $domain]);
        } catch (RegistrarUnavailable) {
            return JobOutcome::needsStaff('credential_missing');
        } catch (TransportFailure) {
            return JobOutcome::retryUncertain('registration_unconfirmed');
        }
        if ($response->status === 401 || $response->status === 403) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        $body = $response->status >= 200 && $response->status <= 299 ? self::json($response) : null;
        if ($body !== null && !array_is_list($body) && !array_key_exists('error', $body)
            && (self::isTrue($body['active'] ?? null) || self::isDate($body['expirydate'] ?? null))) {
            return JobOutcome::succeeded();
        }

        return JobOutcome::retryUncertain('registration_unconfirmed');
    }

    /**
     * PV-195, PV-196, PV-198: sync first (a read buys nothing), then one
     * renew call. A reply without an `error` is believed only once the sync
     * shows the renewed expiry.
     */
    public function renew(RenewalRequest $request): JobOutcome
    {
        try {
            $read = $this->client->call(Go54Operation::DomainSync, $request->domain, ['domain' => $request->domain]);
        } catch (RegistrarUnavailable) {
            return JobOutcome::needsStaff('credential_missing');
        } catch (TransportFailure) {
            return JobOutcome::retry('transport');
        }
        if ($read->status === 401 || $read->status === 403) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        if ($read->status === 429) {
            return JobOutcome::retry('rate_limited');
        }
        $body = $read->status >= 200 && $read->status <= 299 ? self::json($read) : null;
        if ($body === null || array_is_list($body) || array_key_exists('error', $body)) {
            return JobOutcome::retry('registrar_error');
        }
        $expiry = self::expiryDate($body['expirydate'] ?? null);
        if ($expiry === null || !array_key_exists('active', $body)) {
            return JobOutcome::retry('registrar_error');
        }
        if (!self::isTrue($body['active']) || self::isTrue($body['expired'] ?? null)) {
            // Nothing was sent, so the line is refunded.
            return JobOutcome::failed('registrar_refused');
        }
        if ($request->confirmedBy($expiry)) {
            // PV-196: renewed outside this job; never charged again or claimed as ours.
            return JobOutcome::needsStaff('renewed_elsewhere');
        }

        try {
            $response = $this->client->call(Go54Operation::Renew, null, [
                'domain' => $request->domain,
                'regperiod' => (string) $request->years,
                'idnLanguage' => '',
            ] + self::NO_ADDONS);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable) {
            return JobOutcome::needsStaff('credential_missing');
        } catch (TransportFailure) {
            return JobOutcome::retryUncertain('transport');
        }
        $status = $response->status;
        if ($status === 401 || $status === 403) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        if ($status === 429) {
            return JobOutcome::retry('rate_limited');
        }
        $body = self::json($response);
        if ($body !== null && $status >= 200 && $status <= 499 && is_string($body['error'] ?? null)) {
            return JobOutcome::failed('registrar_refused');
        }
        if ($status < 200 || $status > 299) {
            return JobOutcome::retryUncertain('registrar_error');
        }
        if ($body === null || array_is_list($body)) {
            return JobOutcome::retryUncertain('reply_unreadable');
        }

        return $this->confirm($request);
    }

    /** PV-199: the sync must show the renewed expiry; never sends a renewal. */
    public function confirm(RenewalRequest $request): JobOutcome
    {
        return $this->readDomain($request->domain, $request->expiresBefore)->renewalOutcome($request);
    }

    /**
     * PV-302: go54's domain sync, read only. go54's replies for a domain that is
     * not ours are undocumented (GO-10), so go54 never answers "not at registrar"
     * here: anything but a readable expiry is unknown.
     */
    public function readDomain(string $domain, \DateTimeImmutable $recordedExpiry): DomainReading
    {
        try {
            $response = $this->client->call(Go54Operation::DomainSync, $domain, ['domain' => $domain]);
        } catch (RegistrarUnavailable) {
            return DomainReading::unknown(DomainReading::CREDENTIAL_MISSING);
        } catch (TransportFailure) {
            return DomainReading::unknown(DomainReading::REGISTRAR_ERROR);
        }
        if ($response->status === 401 || $response->status === 403) {
            return DomainReading::unknown(DomainReading::UNAUTHORISED);
        }
        if ($response->status === 429) {
            return DomainReading::unknown(DomainReading::RATE_LIMITED);
        }
        $body = $response->status >= 200 && $response->status <= 299 ? self::json($response) : null;
        $expiry = $body === null || array_is_list($body) || array_key_exists('error', $body) ? null : self::expiryDate($body['expirydate'] ?? null);

        return $expiry !== null ? DomainReading::found($expiry) : DomainReading::unknown(DomainReading::REGISTRAR_ERROR);
    }

    /** PV-214, PV-215: a write, behind the DR-4 guard; only the name and the hosts are sent. */
    public function changeNameServers(string $domain, array $hosts): JobOutcome
    {
        $form = ['domain' => $domain];
        foreach ($hosts as $i => $host) {
            $form['nameservers[' . $i . ']'] = $host;
        }
        try {
            $response = $this->client->call(Go54Operation::NameServers, $domain, $form);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable) {
            return JobOutcome::needsStaff('credential_missing');
        } catch (TransportFailure) {
            return JobOutcome::retry('transport');
        }
        $status = $response->status;
        $decoded = self::json($response);
        // A JSON object, `{}` included: the decoder cannot tell `{}` from `[]`, so the text's first character does.
        $body = $decoded !== null && str_starts_with(ltrim($response->body), '{') ? $decoded : null;
        $ok = $status >= 200 && $status <= 299;

        // PV-215: only the status, the shape and a string `error` count; the text is never read.
        return match (true) {
            in_array($status, [301, 302, 401, 403], true) => JobOutcome::needsStaff('registrar_unauthorised'),
            $status === 429 => JobOutcome::retry('rate_limited'),
            $ok && is_string($body['error'] ?? null), $status === 400 => JobOutcome::failed('nameservers_refused'),
            $ok => $body !== null && !array_key_exists('error', $body) ? JobOutcome::succeeded() : JobOutcome::retry('provider_error'),
            $status === 404 => JobOutcome::needsStaff('domain_not_at_registrar'),
            $status >= 400 && $status <= 499 => JobOutcome::needsStaff('registrar_refused'),
            default => JobOutcome::retry('provider_error'),
        };
    }

    /** PV-197: the date of a PV-58 `expirydate`, as UTC midnight (go54 states no zone); anything else is null. */
    public static function expiryDate(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || !self::isDate($value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), new \DateTimeZone('UTC'));

        return $date === false ? null : $date;
    }

    /** PV-58: only a plain true, never a truthy string such as "false". */
    private static function isTrue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    /** PV-58: a real calendar date, YYYY-MM-DD, optionally followed by a time. */
    private static function isDate(mixed $value): bool
    {
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/D', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[1] >= 2000;
    }

    /** @return array<string, string> the module's form fields, flattened for a form body */
    private static function form(RegistrationRequest $request): array
    {
        $r = $request->registrant;
        $form = [
            'domain' => $request->domain,
            'regperiod' => (string) $request->years,
            'idnLanguage' => '',
            'domainfields' => self::NO_DOMAIN_FIELDS,
        ] + self::NO_ADDONS;
        // PV-18: no name servers sent means go54 applies its own default.
        foreach ($request->nameServers as $i => $host) {
            $form['nameservers[ns' . ($i + 1) . ']'] = $host;
        }
        $contact = [
            'firstname' => $r->firstName,
            'lastname' => $r->lastName,
            'fullname' => trim($r->firstName . ' ' . $r->lastName),
            'companyname' => $r->company ?? '',
            'email' => $r->email,
            'address1' => $r->address1,
            'address2' => $r->address2 ?? '',
            'city' => $r->city,
            'state' => $r->region,
            'zipcode' => $r->postcode,
            'postcode' => $r->postcode,
            'country' => $r->country,
            // The registry (EPP) phone form: +CC.NUMBER.
            'phonenumber' => '+' . $r->phoneCountryCode . '.' . $r->phoneNumber,
            'tax_id' => '',
        ];
        // PV-59: the documented call needs all four contacts; each is the customer's own registrant contact.
        foreach (['registrant', 'tech', 'billing', 'admin'] as $role) {
            foreach ($contact as $field => $value) {
                $form['contacts[' . $role . '][' . $field . ']'] = $value;
            }
        }

        return $form;
    }

    /** @return array<array-key, mixed>|null go54 labels its JSON text/html, so the body is parsed whatever the content type */
    private static function json(ProviderResponse $response): ?array
    {
        try {
            return $response->body === '' ? null : ExactJson::decode($response->body);
        } catch (MalformedProviderResponse) {
            return null;
        }
    }
}
