<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Domains\Contacts\DomainContactChanger;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerChanger;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Domains\Sync\RegistrantVerification;
use PaxofiCloud\Application\Domains\Sync\VerificationReader;
use PaxofiCloud\Application\Domains\TransferOut\DomainLocker;
use PaxofiCloud\Application\Domains\TransferOut\TransferCodeRead;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutStatus;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyChanger;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Provisioning\TransferIn\DomainTransferrer;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInRequest;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInStatus;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Registrar\Privacy\PrivacyReply;

/**
 * Domain registration at DomainNameAPI (THREAT-MODEL-PROVISIONING.md PV-15,
 * PV-21): `POST domains/register-with-contacts` and `GET domains/info`, both
 * through the client's guarded call(). Request fields follow the vendor's
 * own client (DR-1, inferred, R-3). Only the status, `success`, `domainName`
 * and `id` of a reply are read. It also changes a registered domain's
 * privacy with `POST domains/privacy` (PV-118 to PV-120, R-26), and renews
 * one with `POST domains/renew`, confirmed through `GET domains/info`
 * (PV-152 to PV-157, confirmed on OTE). It transfers domains in, locks and
 * unlocks them, and reads their transfer code and transfer state
 * (PV-293 to PV-299); production does not use those calls yet (PV-300).
 * It changes a domain's contacts with `PUT domains/contacts/update`
 * (PV-325, PV-328), which production does not use until it is confirmed (PV-333).
 */
final readonly class DomainNameApiRegistrar implements DomainRegistrar, DomainPrivacyChanger, DomainRenewer, DomainNameServerChanger, DomainContactChanger, DomainTransferrer, DomainLocker, VerificationReader
{
    /** The registrar's parking name servers, sent when DOMAIN_DEFAULT_NAMESERVERS is empty (PV-18). */
    public const array DEFAULT_NAME_SERVERS = ['ns1.domainnameapi.com', 'ns2.domainnameapi.com'];
    private const array CONTACT_TYPES = ['Registrant', 'Admin', 'Tech', 'Billing'];

    public function __construct(private DomainNameApiClient $client)
    {
    }

    public function provider(): string
    {
        return DomainNameApiClient::PROVIDER;
    }

    public function simulated(): bool
    {
        return false;
    }

    public function register(RegistrationRequest $request): JobOutcome
    {
        $contacts = array_map(static fn (string $type): array => self::contact($type, $request->registrant), self::CONTACT_TYPES);
        try {
            $response = $this->client->call(DomainNameApiOperation::RegisterWithContacts, [], [
                'domainName' => $request->domain,
                'period' => $request->years,
                'nameServers' => $request->nameServers === [] ? self::DEFAULT_NAME_SERVERS : $request->nameServers,
                'isLocked' => true,
                // PV-106: privacy unless the customer chose public (R-23: price to be confirmed).
                'privacyEnabled' => $request->privacy === WhoisPrivacy::Private,
                'contacts' => $contacts,
                'tldAttributes' => new \stdClass(),
            ]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retryUncertain('transport');
        }

        return self::registered($response, $request->domain);
    }

    public function find(string $domain): JobOutcome
    {
        try {
            $response = $this->client->call(DomainNameApiOperation::DomainInfo, ['DomainName' => $domain]);
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retryUncertain('registration_unconfirmed');
        }
        if (in_array($response->status, [301, 302, 401, 403], true)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        $body = $response->status >= 200 && $response->status <= 299 ? self::json($response) : null;
        if ($body !== null && ($body['success'] ?? null) !== false && self::names($body, $domain)) {
            return JobOutcome::succeeded(self::reference($body));
        }

        return JobOutcome::retryUncertain('registration_unconfirmed');
    }

    /** PV-120: the vendor client's DomainPrivacyInput, which has no reason field. */
    public function changePrivacy(string $domain, WhoisPrivacy $privacy, ?string $contactEmail = null): JobOutcome
    {
        try {
            $response = $this->client->call(DomainNameApiOperation::Privacy, [], [
                'domainName' => $domain,
                'privacyStatus' => $privacy === WhoisPrivacy::Private,
            ]);
        } catch (RegistrarWritesDisabled) {
            return PrivacyReply::writesDisabled();
        } catch (RegistrarUnavailable $e) {
            return PrivacyReply::ofUnavailable($e);
        }
        $outcome = PrivacyReply::ofStatus($response->status);
        // PV-119: a 2xx that says it did not succeed is a refusal, for staff.
        if ($outcome->result === JobOutcome::SUCCEEDED && (self::json($response)['success'] ?? null) === false) {
            return JobOutcome::needsStaff('privacy_refused');
        }

        return $outcome;
    }

    /** PV-171, PV-172: a write, behind the DR-4 guard; only the name and the hosts are sent. */
    public function changeNameServers(string $domain, array $hosts): JobOutcome
    {
        try {
            $response = $this->client->call(DomainNameApiOperation::NameServers, [], [
                'domainName' => $domain,
                'nameServers' => $hosts,
            ]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retry('transport');
        }

        return DomainNameApiNameServerReply::of($response);
    }

    /**
     * PV-325, PV-328: a write, behind the DR-4 guard. The same four contacts as
     * at registration (PV-17), in the register call's shape (DR-1, inferred,
     * R-3: to be confirmed on OTE before production uses it, PV-333).
     */
    public function changeContacts(string $domain, Registrant $registrant): JobOutcome
    {
        try {
            $response = $this->client->call(DomainNameApiOperation::Contacts, [], [
                'domainName' => $domain,
                'contacts' => array_map(static fn (string $type): array => self::contact($type, $registrant), self::CONTACT_TYPES),
            ]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retry('transport');
        }
        $outcome = DomainNameApiNameServerReply::of($response);

        // The registry's refusal of the contact is the customer's to fix, as for name servers.
        return $outcome->result === JobOutcome::FAILED ? JobOutcome::failed('contacts_refused') : $outcome;
    }

    /** PV-152, PV-154: a write, behind the DR-4 guard; only the name and the period are sent. */
    public function renew(RenewalRequest $request): JobOutcome
    {
        try {
            $response = $this->client->call(DomainNameApiOperation::Renew, [], [
                'domainName' => $request->domain,
                'period' => $request->years,
            ]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retryUncertain('transport');
        }

        return DomainNameApiRenewalReply::ofRenew($response, $request);
    }

    /** PV-145, PV-155: reads the expiry the registrar holds; never sends a renewal. */
    public function confirm(RenewalRequest $request): JobOutcome
    {
        return $this->readDomain($request->domain, $request->expiresBefore)->renewalOutcome($request);
    }

    /** PV-302: `GET domains/info`, read only. */
    public function readDomain(string $domain, \DateTimeImmutable $recordedExpiry): DomainReading
    {
        try {
            $response = $this->client->call(DomainNameApiOperation::DomainInfo, ['DomainName' => $domain]);
        } catch (RegistrarUnavailable $e) {
            return DomainReading::unknown($e->reason === 'credential_missing' ? DomainReading::CREDENTIAL_MISSING : DomainReading::REGISTRAR_ERROR);
        }

        return DomainNameApiRenewalReply::reading($response, $domain);
    }

    /**
     * PV-331: `GET contacts/verification/check` for the registrant handle the
     * domain's own read gave, read only. Any failure is "unknown".
     */
    public function readVerification(string $domain, string $registrantHandle): ?RegistrantVerification
    {
        try {
            $response = $this->client->call(DomainNameApiOperation::VerificationCheck, ['HandleCode' => $registrantHandle]);
        } catch (RegistrarUnavailable) {
            return null;
        }

        return DomainNameApiRenewalReply::verification($response);
    }

    /** PV-293, PV-294: a write, behind the DR-4 guard; the code goes only into this body. */
    public function transfer(TransferInRequest $request): JobOutcome
    {
        $contacts = array_map(static fn (string $type): array => self::contact($type, $request->registrant), self::CONTACT_TYPES);
        try {
            $response = $this->client->call(DomainNameApiOperation::Transfer, [], [
                'domainName' => $request->domain,
                'authCode' => $request->authCode(),
                'period' => $request->years,
                'contacts' => $contacts,
            ]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retryUncertain('transport');
        }

        return DomainNameApiTransferReply::ofTransfer($response);
    }

    /** PV-295: reads the state; never sends a transfer. */
    public function transferStatus(string $domain): TransferInStatus
    {
        $response = $this->info($domain);

        return $response instanceof JobOutcome ? TransferInStatus::problem($response) : DomainNameApiTransferReply::transferInStatus($response, $domain);
    }

    /** PV-301: DomainNameAPI's transfer body has no privacy field, so it is set with the privacy call once the domain is ours. */
    public function applyPrivacy(string $domain, WhoisPrivacy $privacy): JobOutcome
    {
        return $this->changePrivacy($domain, $privacy);
    }

    /** PV-296: a write, behind the DR-4 guard; the path is the instruction and only the name is sent. */
    public function setLock(string $domain, bool $locked): JobOutcome
    {
        try {
            $response = $this->client->call($locked ? DomainNameApiOperation::Lock : DomainNameApiOperation::Unlock, [], ['domainName' => $domain]);
        } catch (RegistrarWritesDisabled) {
            return JobOutcome::needsStaff('writes_disabled');
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retry('transport');
        }

        return DomainNameApiTransferReply::ofLock($response);
    }

    /** PV-297: read only; the code is held only in the returned value. */
    public function authCode(string $domain): TransferCodeRead
    {
        $response = $this->info($domain);

        return $response instanceof JobOutcome ? TransferCodeRead::problem($response) : DomainNameApiTransferReply::authCode($response, $domain);
    }

    /** PV-298: read only. */
    public function transferOutStatus(string $domain): TransferOutStatus
    {
        $response = $this->info($domain);

        return $response instanceof JobOutcome ? TransferOutStatus::problem($response) : DomainNameApiTransferReply::transferOutStatus($response, $domain);
    }

    /** `GET domains/info` for the transfer and lock reads, or the outcome when it could not be sent. */
    private function info(string $domain): ProviderResponse|JobOutcome
    {
        try {
            return $this->client->call(DomainNameApiOperation::DomainInfo, ['DomainName' => $domain]);
        } catch (RegistrarUnavailable $e) {
            return $e->reason === 'credential_missing' ? JobOutcome::needsStaff('credential_missing') : JobOutcome::retry('transport');
        }
    }

    /** PV-21 for a register reply. */
    private static function registered(ProviderResponse $response, string $domain): JobOutcome
    {
        $status = $response->status;
        if (in_array($status, [301, 302, 401, 403], true)) {
            return JobOutcome::needsStaff('registrar_unauthorised');
        }
        if ($status === 429) {
            return JobOutcome::retry('rate_limited');
        }
        if (in_array($status, [400, 404, 409, 422], true)) {
            return JobOutcome::failed('registrar_refused');
        }
        if ($status < 200 || $status > 299) {
            return JobOutcome::retryUncertain('registrar_error');
        }
        $body = self::json($response);
        if ($body !== null && ($body['success'] ?? null) === false) {
            return JobOutcome::failed('registrar_refused');
        }
        if ($body !== null && self::names($body, $domain)) {
            return JobOutcome::succeeded(self::reference($body));
        }

        return JobOutcome::retryUncertain('reply_unreadable');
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

    /** @param array<array-key, mixed> $body */
    private static function names(array $body, string $domain): bool
    {
        $name = $body['domainName'] ?? $body['name'] ?? null;

        return is_string($name) && strtolower($name) === $domain;
    }

    /** @param array<array-key, mixed> $body */
    private static function reference(array $body): ?string
    {
        // ExactJson keeps numbers as their text (DR-5).
        $id = $body['id'] ?? null;

        return is_string($id) && preg_match('/^[1-9][0-9]{0,18}$/', $id) === 1 ? $id : null;
    }

    /** @return array<string, string|bool> */
    private static function contact(string $type, Registrant $r): array
    {
        return [
            'contactType' => $type,
            'firstName' => $r->firstName,
            'lastName' => $r->lastName,
            'companyName' => $r->company ?? '',
            'eMail' => $r->email,
            'address' => $r->address2 === null ? $r->address1 : $r->address1 . ' ' . $r->address2,
            'city' => $r->city,
            'state' => $r->region,
            'country' => $r->country,
            'postalCode' => $r->postcode,
            'phoneCountryCode' => $r->phoneCountryCode,
            'phone' => $r->phoneNumber,
            'faxCountryCode' => '',
            'fax' => '',
            'isHidden' => false,
        ];
    }
}
