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
 * PV-24). The fields are those go54's own WHMCS module sends; its replies are
 * undocumented (R-3), so a register reply that looks fine is confirmed by
 * looking the domain up before the job succeeds. Only the status, an `error`
 * field and the `domain` field are read.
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
            $response = $this->client->call(Go54Operation::DomainInformation, $domain);
        } catch (RegistrarUnavailable) {
            return JobOutcome::needsStaff('credential_missing');
        } catch (TransportFailure) {
            return JobOutcome::retryUncertain('registration_unconfirmed');
        }
        if ($response->status === 401 || $response->status === 403) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        $body = $response->status >= 200 && $response->status <= 299 ? self::json($response) : null;
        $name = $body['domain'] ?? null;
        if ($body !== null && !array_key_exists('error', $body) && is_string($name) && strtolower($name) === $domain) {
            return JobOutcome::succeeded();
        }

        return JobOutcome::retryUncertain('registration_unconfirmed');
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
            'addons[idprotection]' => '0',
        ];
        // PV-18: no name servers sent means go54 applies its own default.
        foreach ($request->nameServers as $i => $host) {
            $form['nameservers[ns' . ($i + 1) . ']'] = $host;
        }
        $contact = [
            'firstname' => $r->firstName,
            'lastname' => $r->lastName,
            'companyname' => $r->company ?? '',
            'email' => $r->email,
            'address1' => $r->address1,
            'address2' => $r->address2 ?? '',
            'city' => $r->city,
            'state' => $r->region,
            'postcode' => $r->postcode,
            'country' => $r->country,
            // The registry (EPP) phone form: +CC.NUMBER.
            'phonenumber' => '+' . $r->phoneCountryCode . '.' . $r->phoneNumber,
            'tax_id' => '',
        ];
        foreach ($contact as $field => $value) {
            $form['contacts[registrant][' . $field . ']'] = $value;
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
