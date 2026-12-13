<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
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
 * `active` and `expirydate` fields are read.
 */
final readonly class Go54Registrar implements DomainRegistrar
{
    /** serialize([]) base64-encoded: "no extra registry fields", as the module sends them. */
    private const string NO_DOMAIN_FIELDS = 'YTowOnt9';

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

    /** PV-58: only a plain true, never a truthy string such as "false". */
    private static function isTrue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    /** PV-58: a real calendar date, YYYY-MM-DD, optionally followed by a time. */
    private static function isDate(mixed $value): bool
    {
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/', $value, $m) !== 1) {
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
            'addons[dnsmanagement]' => '0',
            'addons[emailforwarding]' => '0',
            // PV-106, PV-112: go54 ID protection is paid (R-23); .ng names are private by the registry anyway.
            'addons[idprotection]' => '0',
        ];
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
