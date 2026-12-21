<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Namecheap;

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
 * the whoisguard commands (§4.17, PV-132 to PV-139). A domain is renewed
 * with `namecheap.domains.renew` and confirmed through getInfo (§4.20,
 * PV-158 to PV-164). Name servers are set with `namecheap.domains.dns.setCustom`
 * (§4.26, PV-212, PV-213).
 */
final readonly class NamecheapRegistrar implements DomainRegistrar, DomainPrivacyChanger, DomainRenewer, DomainNameServerChanger, DomainReader
{
    private const array CONTACT_BLOCKS = ['Registrant', 'Tech', 'Admin', 'AuxBilling'];
    /** PV-132: at most this many getList pages of 100 are read per change. */
    public const int MAX_LIST_PAGES = 20;
    /** PV-135: privacy "does not exist or is already enabled/disabled". */
    private const string ALREADY_OR_ABSENT = '2011331';
    /** PV-135: the forwarded email address is not valid. */
    private const string FORWARD_EMAIL_INVALID = '2011369';
    /** PV-161: renew errors that come before any order, so nothing was charged. */
    private const array RENEW_REFUSALS = [
        '2020166', // expired: needs reactivation (PV-159)
        '2011170', // promotion code
        '2011280', // TLD invalid
        '2528166', // order creation failed
        '2015170', '2015167', '2015610', '2515623', '2511623', '2515610', // premium
    ];
    /** PV-161: "the order chargeable for the Username is not found", at the authentication phase. */
    private const string RENEW_CHARGEABLE_MISSING = '2033409';
    /** PV-161: "Domain is not associated with your account". */
    private const string RENEW_NOT_OURS = '2016166';
    /** PV-162: getInfo's invalid domain, and its unavailable or access denied. */
    private const array INFO_NOT_OURS = ['2030166', '4011103'];
    /** PV-213: setCustom's "domain not found" and "not associated with your account". */
    private const array DNS_NOT_OURS = ['2019166', '2016166'];
    /** PV-213: "edit permission for domain is not supported". */
    private const string DNS_NOT_EDITABLE = '2030166';
    /** PV-213: the registry, through Enom, refused the change (for example an unknown host). */
    private const string DNS_REGISTRY_REFUSED = '3031510';
    private const string EXPIRED_DATE = '/^(\d{1,2})\/(\d{1,2})\/(\d{4})(?: (\d{1,2}):(\d{2}):(\d{2}) (AM|PM))?$/';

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

    /** PV-158, PV-161: a write behind the DR-4 guard, with the name and years only. */
    public function renew(RenewalRequest $request): JobOutcome
    {
        try {
            $response = $this->client->post(NamecheapOperation::DomainsRenew, [
                'DomainName' => $request->domain,
                'Years' => (string) $request->years,
            ]);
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
        $reply = self::reply($response, 'DomainRenewResult', ['DomainName', 'Renew'], ['ExpiredDate']);
        if ($reply === null) {
            return JobOutcome::retryUncertain('reply_unreadable');
        }
        if (!$reply->ok) {
            return match (true) {
                self::unauthorised($reply->errors), in_array(self::RENEW_CHARGEABLE_MISSING, $reply->errors, true) => JobOutcome::needsStaff('registrar_unauthorised'),
                in_array(self::RENEW_NOT_OURS, $reply->errors, true) => JobOutcome::needsStaff('domain_not_at_registrar'),
                // Only when every error is a published pre-order refusal; anything else may follow an order.
                array_diff($reply->errors, self::RENEW_REFUSALS) === [] => JobOutcome::failed('registrar_refused'),
                default => JobOutcome::retryUncertain('registrar_error'),
            };
        }
        $result = $reply->result ?? [];
        $expiry = self::expiredDate($reply->texts['ExpiredDate'] ?? null);
        if (strtolower($result['DomainName'] ?? '') === $request->domain && strtolower($result['Renew'] ?? '') === 'true'
            && $expiry !== null && $request->confirmedBy($expiry)) {
            return JobOutcome::succeeded();
        }

        return JobOutcome::retryUncertain('renewal_unconfirmed');
    }

    /** PV-145, PV-162: reads the expiry Namecheap holds; never sends a renewal. */
    public function confirm(RenewalRequest $request): JobOutcome
    {
        return $this->readDomain($request->domain, $request->expiresBefore)->renewalOutcome($request);
    }

    /** PV-302: `domains.getInfo`, read only; a domain we do not own is not ours. */
    public function readDomain(string $domain, \DateTimeImmutable $recordedExpiry): DomainReading
    {
        try {
            $response = $this->client->post(NamecheapOperation::DomainsGetInfo, ['DomainName' => $domain]);
        } catch (RegistrarUnavailable $e) {
            return DomainReading::unknown($e->reason === 'credential_missing' ? DomainReading::CREDENTIAL_MISSING : DomainReading::REGISTRAR_ERROR);
        }
        if (self::refusedCredential($response->status)) {
            return DomainReading::unknown(DomainReading::UNAUTHORISED);
        }
        if ($response->status === 429) {
            return DomainReading::unknown(DomainReading::RATE_LIMITED);
        }
        $reply = $response->status >= 200 && $response->status <= 299 ? self::reply($response, 'DomainGetInfoResult', ['DomainName', 'IsOwner'], ['ExpiredDate']) : null;
        if ($reply === null) {
            return DomainReading::unknown(DomainReading::REGISTRAR_ERROR);
        }
        if (!$reply->ok) {
            return match (true) {
                self::unauthorised($reply->errors) => DomainReading::unknown(DomainReading::UNAUTHORISED),
                array_intersect($reply->errors, self::INFO_NOT_OURS) !== [] => DomainReading::notAtRegistrar(),
                default => DomainReading::unknown(DomainReading::REGISTRAR_ERROR),
            };
        }
        $result = $reply->result ?? [];
        if (strtolower($result['DomainName'] ?? '') !== $domain) {
            return DomainReading::unknown(DomainReading::REGISTRAR_ERROR);
        }
        if (strtolower($result['IsOwner'] ?? '') !== 'true') {
            return DomainReading::notAtRegistrar();
        }
        $expiry = self::expiredDate($reply->texts['ExpiredDate'] ?? null);

        return $expiry !== null ? DomainReading::found($expiry) : DomainReading::unknown(DomainReading::REGISTRAR_ERROR);
    }

    /** PV-160: `M/D/YYYY`, optionally with `h:mm:ss AM|PM`, read as UTC; anything else is no date. */
    public static function expiredDate(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || preg_match(self::EXPIRED_DATE, $value, $m) !== 1) {
            return null;
        }
        [$month, $day, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if (!checkdate($month, $day, $year)) {
            return null;
        }
        [$hour, $minute, $second] = [0, 0, 0];
        if (isset($m[4], $m[5], $m[6], $m[7])) {
            [$hour, $minute, $second] = [(int) $m[4], (int) $m[5], (int) $m[6]];
            if ($hour < 1 || $hour > 12 || $minute > 59 || $second > 59) {
                return null;
            }
            $hour = $hour % 12 + ($m[7] === 'PM' ? 12 : 0);
        }

        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->setDate($year, $month, $day)
            ->setTime($hour, $minute, $second);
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

    /** PV-212, PV-213: a write, behind the DR-4 guard; only SLD, TLD and the hosts are sent. */
    public function changeNameServers(string $domain, array $hosts): JobOutcome
    {
        $dot = strpos($domain, '.');
        if ($dot === false || $dot === 0) {
            return JobOutcome::needsStaff('registrar_refused');
        }
        try {
            $response = $this->client->post(NamecheapOperation::DnsSetCustom, [
                'SLD' => substr($domain, 0, $dot),
                'TLD' => substr($domain, $dot + 1),
                'Nameservers' => implode(',', $hosts),
            ]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retry('transport');
        }
        if ($outcome = self::httpRefusal($response->status)) {
            return $outcome;
        }
        $reply = self::reply($response, 'DomainDNSSetCustomResult', ['Domain', 'Updated']);
        if ($reply === null) {
            return JobOutcome::retry('provider_error');
        }
        if (!$reply->ok) {
            return match (true) {
                self::unauthorised($reply->errors) => JobOutcome::needsStaff('registrar_unauthorised'),
                array_intersect(self::DNS_NOT_OURS, $reply->errors) !== [] => JobOutcome::needsStaff('domain_not_at_registrar'),
                in_array(self::DNS_NOT_EDITABLE, $reply->errors, true) => JobOutcome::needsStaff('registrar_refused'),
                in_array(self::DNS_REGISTRY_REFUSED, $reply->errors, true) => JobOutcome::failed('nameservers_refused'),
                default => JobOutcome::retry('provider_error'),
            };
        }
        $result = $reply->result ?? [];
        if (strtolower($result['Domain'] ?? '') !== $domain) {
            return JobOutcome::retry('provider_error');
        }

        return strtolower($result['Updated'] ?? '') === 'true' ? JobOutcome::succeeded() : JobOutcome::needsStaff('registrar_refused');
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

    /**
     * @param list<string> $attributes
     * @param list<string> $texts
     */
    private static function reply(ProviderResponse $response, string $element, array $attributes, array $texts = []): ?NamecheapReply
    {
        try {
            return NamecheapReply::parse($response->body, $element, $attributes, $texts);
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
