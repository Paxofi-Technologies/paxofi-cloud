<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Namecheap;

use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyChanger;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Registrar\Privacy\PrivacyReply;

/**
 * Domain registration at Namecheap (THREAT-MODEL-PROVISIONING.md §4.11,
 * PV-77 to PV-83): `namecheap.domains.create` and `namecheap.domains.getInfo`
 * through the client's guarded post(). Namecheap's create error numbers are
 * not published where we can read them, so every error we cannot name is
 * uncertain and only the lookup decides (PV-81, R-16). Premium, early-access
 * and promotion parameters are never sent (PV-78). Privacy is changed with
 * the whoisguard commands (§4.17, PV-132 to PV-139).
 */
final readonly class NamecheapRegistrar implements DomainRegistrar, DomainPrivacyChanger
{
    private const array CONTACT_BLOCKS = ['Registrant', 'Tech', 'Admin', 'AuxBilling'];
    /** PV-132: at most this many getList pages of 100 are read per change. */
    public const int MAX_LIST_PAGES = 20;
    /** PV-135: privacy "does not exist or is already enabled/disabled". */
    private const string ALREADY_OR_ABSENT = '2011331';
    /** PV-135: the forwarded email address is not valid. */
    private const string FORWARD_EMAIL_INVALID = '2011369';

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
        // PV-106, PV-136: the free Withheld for Privacy subscription is always added, and
        // switched on unless the customer chose public, so a later change has one to switch.
        $parameters = [
            'DomainName' => $request->domain,
            'Years' => (string) $request->years,
            'AddFreeWhoisguard' => 'yes',
            'WGEnabled' => $request->privacy === WhoisPrivacy::Private ? 'yes' : 'no',
        ];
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

    public function changePrivacy(string $domain, WhoisPrivacy $privacy, ?string $contactEmail = null): JobOutcome
    {
        $parameters = [];
        if ($privacy === WhoisPrivacy::Private) {
            // PV-134: the account owner's own email, checked before anything is sent.
            if ($contactEmail === null || strlen($contactEmail) > 70 || filter_var($contactEmail, FILTER_VALIDATE_EMAIL) === false) {
                return JobOutcome::needsStaff('forward_email_unusable');
            }
            $parameters['ForwardedToEmail'] = $contactEmail;
        }
        try {
            $found = $this->subscription($domain);
            if ($found instanceof JobOutcome) {
                return $found;
            }
            $operation = $privacy === WhoisPrivacy::Private ? NamecheapOperation::WhoisguardEnable : NamecheapOperation::WhoisguardDisable;
            $response = $this->client->post($operation, ['WhoisguardID' => $found] + $parameters);
        } catch (RegistrarWritesDisabled) {
            return PrivacyReply::writesDisabled();
        } catch (RegistrarUnavailable $e) {
            return PrivacyReply::ofUnavailable($e);
        }
        if ($outcome = self::httpRefusal($response->status)) {
            return $outcome;
        }
        $element = $privacy === WhoisPrivacy::Private ? 'WhoisguardEnableResult' : 'WhoisguardDisableResult';
        $reply = self::reply($response, $element, ['DomainName', 'IsSuccess']);
        if ($reply === null) {
            return JobOutcome::retry('provider_error');
        }
        if (!$reply->ok) {
            return match (true) {
                self::unauthorised($reply->errors) => JobOutcome::needsStaff('registrar_unauthorised'),
                // PV-135, R-31: the subscription was just found in our account, so this is "already in that state".
                $reply->errors === [self::ALREADY_OR_ABSENT] => JobOutcome::succeeded(),
                in_array(self::FORWARD_EMAIL_INVALID, $reply->errors, true) => JobOutcome::needsStaff('forward_email_unusable'),
                default => JobOutcome::retry('provider_error'),
            };
        }
        $result = $reply->result ?? [];
        if (strtolower($result['DomainName'] ?? '') !== $domain) {
            return JobOutcome::retry('provider_error');
        }

        return strtolower($result['IsSuccess'] ?? '') === 'true' ? JobOutcome::succeeded() : JobOutcome::needsStaff('privacy_refused');
    }

    /**
     * PV-132: the one privacy subscription allotted to this domain in our
     * account, found by exact name; Status is never relied on.
     *
     * @throws RegistrarUnavailable
     */
    private function subscription(string $domain): string|JobOutcome
    {
        $ids = [];
        for ($page = 1; $page <= self::MAX_LIST_PAGES; $page++) {
            $response = $this->client->post(NamecheapOperation::WhoisguardGetList, ['ListType' => 'ALLOTED', 'Page' => (string) $page, 'PageSize' => '100']);
            if ($outcome = self::httpRefusal($response->status)) {
                return $outcome;
            }
            try {
                $list = NamecheapItems::parse($response->body, 'Whoisguard', ['ID', 'DomainName']);
            } catch (MalformedProviderResponse) {
                return JobOutcome::retry('provider_error');
            }
            if (!$list->ok) {
                return self::unauthorised($list->errors) ? JobOutcome::needsStaff('registrar_unauthorised') : JobOutcome::retry('provider_error');
            }
            foreach ($list->items as $item) {
                if (strtolower($item['DomainName'] ?? '') !== $domain) {
                    continue;
                }
                $id = $item['ID'] ?? '';
                if (preg_match('/^[1-9][0-9]{0,9}$/', $id) !== 1) {
                    return JobOutcome::retry('provider_error');
                }
                $ids[$id] = true;
            }
            $seen = ($page - 1) * 100 + count($list->items);
            if ($ids !== [] || $list->items === [] || $list->total === null || $seen >= $list->total) {
                return match (count($ids)) {
                    0 => JobOutcome::needsStaff('privacy_not_present'),
                    1 => (string) array_key_first($ids),
                    default => JobOutcome::needsStaff('privacy_ambiguous'),
                };
            }
        }

        return JobOutcome::needsStaff('privacy_lookup_too_large');
    }

    /** PV-135: the HTTP status alone decides, before the body is read. */
    private static function httpRefusal(int $status): ?JobOutcome
    {
        return match (true) {
            self::refusedCredential($status) => JobOutcome::needsStaff('registrar_unauthorised'),
            $status === 429 => JobOutcome::retry('rate_limited'),
            $status < 200 || $status > 299 => JobOutcome::retry('provider_error'),
            default => null,
        };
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
