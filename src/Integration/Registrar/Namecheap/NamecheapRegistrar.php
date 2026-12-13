<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Namecheap;

use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;

/**
 * Domain registration at Namecheap (THREAT-MODEL-PROVISIONING.md §4.11,
 * PV-77 to PV-83): `namecheap.domains.create` and `namecheap.domains.getInfo`
 * through the client's guarded post(). Namecheap's create error numbers are
 * not published where we can read them, so every error we cannot name is
 * uncertain and only the lookup decides (PV-81, R-16). Premium, early-access
 * and promotion parameters are never sent (PV-78).
 */
final readonly class NamecheapRegistrar implements DomainRegistrar
{
    private const array CONTACT_BLOCKS = ['Registrant', 'Tech', 'Admin', 'AuxBilling'];

    public function __construct(private NamecheapClient $client)
    {
    }

    public function provider(): string
    {
        return NamecheapClient::PROVIDER;
    }

    public function simulated(): bool
    {
        return false;
    }

    public function register(RegistrationRequest $request): JobOutcome
    {
        // PV-79: Namecheap requires a postcode; nothing is invented.
        if ($request->registrant->postcode === '') {
            return JobOutcome::needsStaff('postcode_missing');
        }
        $parameters = ['DomainName' => $request->domain, 'Years' => (string) $request->years, 'AddFreeWhoisguard' => 'no', 'WGEnabled' => 'no'];
        // PV-106: Namecheap's free Withheld for Privacy, unless the customer chose public.
        if ($request->privacy === WhoisPrivacy::Private) {
            $parameters['AddFreeWhoisguard'] = 'yes';
            $parameters['WGEnabled'] = 'yes';
        }
        if ($request->nameServers !== []) {
            $parameters['Nameservers'] = implode(',', $request->nameServers);
        }
        foreach (self::CONTACT_BLOCKS as $block) {
            foreach (self::contact($request->registrant) as $field => $value) {
                $parameters[$block . $field] = $value;
            }
        }
        try {
            $response = $this->client->post(NamecheapOperation::DomainsCreate, $parameters);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retryUncertain('transport');
        }
        $status = $response->status;
        if (self::refusedCredential($status)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        if ($status === 429) {
            return JobOutcome::retry('rate_limited');
        }
        if ($status < 200 || $status > 299) {
            return JobOutcome::retryUncertain('registrar_error');
        }
        $reply = self::reply($response, 'DomainCreateResult', ['Domain', 'Registered', 'DomainID']);
        if ($reply === null) {
            return JobOutcome::retryUncertain('reply_unreadable');
        }
        if (!$reply->ok) {
            // PV-81: only a credential refusal is certain; any other error may have followed an order.
            return self::unauthorised($reply->errors) ? JobOutcome::needsStaff('registrar_unauthorised') : JobOutcome::retryUncertain('registrar_error');
        }
        $result = $reply->result ?? [];
        if (strtolower($result['Domain'] ?? '') === $request->domain && strtolower($result['Registered'] ?? '') === 'true') {
            return JobOutcome::succeeded(self::reference($result['DomainID'] ?? null));
        }

        // PV-80: not confirmed (for example a non-real-time registration); the next attempt looks it up.
        return JobOutcome::retryUncertain('registration_unconfirmed');
    }

    public function find(string $domain): JobOutcome
    {
        try {
            $response = $this->client->post(NamecheapOperation::DomainsGetInfo, ['DomainName' => $domain]);
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retryUncertain('registration_unconfirmed');
        }
        if (self::refusedCredential($response->status)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        $reply = $response->status >= 200 && $response->status <= 299 ? self::reply($response, 'DomainGetInfoResult', ['DomainName', 'IsOwner', 'ID']) : null;
        if ($reply !== null && !$reply->ok && self::unauthorised($reply->errors)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        $result = $reply === null ? [] : ($reply->result ?? []);
        // PV-82: ours only when the name matches and Namecheap says we own it.
        if ($reply !== null && $reply->ok && strtolower($result['DomainName'] ?? '') === $domain && strtolower($result['IsOwner'] ?? '') === 'true') {
            return JobOutcome::succeeded(self::reference($result['ID'] ?? null));
        }

        return JobOutcome::retryUncertain('registration_unconfirmed');
    }

    /** NC-8: a redirect or 401/403 is the credential or IP whitelist, refused before any order. */
    private static function refusedCredential(int $status): bool
    {
        return in_array($status, [301, 302, 401, 403], true);
    }

    /** @param list<string> $attributes */
    private static function reply(ProviderResponse $response, string $element, array $attributes): ?NamecheapReply
    {
        try {
            return NamecheapReply::parse($response->body, $element, $attributes);
        } catch (MalformedProviderResponse) {
            return null;
        }
    }

    /** @param list<string> $errors NC-8: credential or IP whitelist refusals */
    private static function unauthorised(array $errors): bool
    {
        return NamecheapClient::errorReason($errors) === 'unauthorised';
    }

    private static function reference(?string $id): ?string
    {
        return $id !== null && preg_match('/^[1-9][0-9]{0,18}$/', $id) === 1 ? $id : null;
    }

    /** @return array<string, string> one contact block's fields, without the block prefix (PV-78) */
    private static function contact(Registrant $r): array
    {
        $fields = [
            'FirstName' => $r->firstName,
            'LastName' => $r->lastName,
            'Address1' => $r->address1,
            'City' => $r->city,
            'StateProvince' => $r->region,
            'PostalCode' => $r->postcode,
            'Country' => $r->country,
            // The registry (EPP) phone form: +CC.NUMBER.
            'Phone' => '+' . $r->phoneCountryCode . '.' . $r->phoneNumber,
            'EmailAddress' => $r->email,
        ];
        if ($r->address2 !== null) {
            $fields['Address2'] = $r->address2;
        }
        if ($r->company !== null) {
            $fields['OrganizationName'] = $r->company;
        }

        return $fields;
    }
}
