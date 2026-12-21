<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Simulated;

use PaxofiCloud\Application\Domains\Contacts\DomainContactChanger;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerChanger;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyChanger;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Domains\Sync\RegistrantVerification;
use PaxofiCloud\Application\Domains\Sync\VerificationReader;
use PaxofiCloud\Application\Domains\TransferOut\DomainLocker;
use PaxofiCloud\Application\Domains\TransferOut\TransferCodeRead;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutStatus;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Provisioning\TransferIn\DomainTransferrer;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInRequest;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInStatus;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/**
 * The registrar staging uses instead of a real one (THREAT-MODEL-PROVISIONING.md
 * PV-16, CEO decision 11 Dec 2026). It makes no network call and spends
 * nothing; it answers as the named registrar would, so the whole flow can be
 * tested. Names starting `simulate-taken-` are refused and names starting
 * `simulate-timeout-` behave like a timeout. It cannot be built in production.
 * It also changes the privacy of the domains it "registered" (PV-126):
 * `simulate-privacy-refused-` names are refused, for testing the staff path.
 * It renews them too (PV-150), with the same `simulate-taken-` and
 * `simulate-timeout-` behaviour; a simulated timeout never completed, so
 * confirming it finds the term not renewed.
 * It changes their name servers (PV-171): a host starting `simulate-refused`
 * is refused as the registry would, for testing the customer's failed path.
 * It takes transfers in (PV-269): `simulate-taken-` is refused at once,
 * `simulate-timeout-` times out and is then not found, `simulate-rejected-`
 * is rejected and `simulate-pending-` stays pending; any other name completes
 * at the first status read, with an expiry one year later.
 * It locks, unlocks and reads transfer codes (PV-283): `simulate-timeout-`
 * times out; the code is random for each read. `simulate-pending-out-` shows a
 * transfer out under way and `simulate-gone-` one that has left us.
 * It answers the daily sync (PV-309): our own expiry, except that
 * `simulate-gone-` is not at the registrar, `simulate-expiry-differs-` is
 * held 30 days longer, and `simulate-timeout-` cannot be read.
 */
final readonly class SimulatedRegistrar implements DomainRegistrar, DomainPrivacyChanger, DomainRenewer, DomainNameServerChanger, DomainContactChanger, DomainTransferrer, DomainLocker, VerificationReader
{
    public const string TRANSFER_OUT_PENDING = 'simulate-pending-out-';
    public const string TRANSFER_OUT_GONE = 'simulate-gone-';
    public const string TRANSFER_REJECTED = 'simulate-rejected-';
    public const string TRANSFER_PENDING = 'simulate-pending-';
    public const string NAMESERVER_REFUSED = 'simulate-refused';
    public const string CONTACT_REFUSED = 'simulate-contact-refused-';
    public const string PRIVACY_REFUSED = 'simulate-privacy-refused-';
    public const string TAKEN = 'simulate-taken-';
    public const string TIMEOUT = 'simulate-timeout-';
    public const string EXPIRY_DIFFERS = 'simulate-expiry-differs-';
    /** PV-331: the registrant has not confirmed their email. */
    public const string UNVERIFIED = 'simulate-unverified-';
    private const string HANDLE = 'SIM-REGISTRANT';

    public function __construct(private string $provider, string $appEnv)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('The simulated registrar is never used in production.');
        }
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function simulated(): bool
    {
        return true;
    }

    public function register(RegistrationRequest $request): JobOutcome
    {
        if (str_starts_with($request->domain, self::TAKEN)) {
            return JobOutcome::failed('registrar_refused');
        }
        if (str_starts_with($request->domain, self::TIMEOUT)) {
            return JobOutcome::retryUncertain('transport');
        }

        return JobOutcome::succeeded(self::reference($request->domain));
    }

    public function find(string $domain): JobOutcome
    {
        // A simulated timeout never completed, so the lookup finds nothing (the R-5 path, ending with staff).
        return str_starts_with($domain, self::TIMEOUT) || str_starts_with($domain, self::TAKEN)
            ? JobOutcome::retryUncertain('registration_unconfirmed')
            : JobOutcome::succeeded(self::reference($domain));
    }

    public function renew(RenewalRequest $request): JobOutcome
    {
        if (str_starts_with($request->domain, self::TAKEN)) {
            return JobOutcome::failed('registrar_refused');
        }
        if (str_starts_with($request->domain, self::TIMEOUT)) {
            return JobOutcome::retryUncertain('transport');
        }

        return JobOutcome::succeeded(self::reference($request->domain));
    }

    public function confirm(RenewalRequest $request): JobOutcome
    {
        // The simulator's registry: a timed-out renewal left the old expiry, every other one is renewed.
        $registryExpiry = str_starts_with($request->domain, self::TIMEOUT) || str_starts_with($request->domain, self::TAKEN)
            ? $request->expiresBefore
            : $request->newExpiry();

        return $request->confirmedBy($registryExpiry) ? JobOutcome::succeeded(self::reference($request->domain)) : JobOutcome::retryUncertain('renewal_unconfirmed');
    }

    /** PV-309: answers from our own expiry, with test names for each other case. */
    public function readDomain(string $domain, \DateTimeImmutable $recordedExpiry): DomainReading
    {
        return match (true) {
            str_starts_with($domain, self::TRANSFER_OUT_GONE) => DomainReading::notAtRegistrar(),
            str_starts_with($domain, self::TIMEOUT) => DomainReading::unknown(DomainReading::REGISTRAR_ERROR),
            str_starts_with($domain, self::EXPIRY_DIFFERS) => DomainReading::found($recordedExpiry->modify('+30 days'), self::HANDLE),
            default => DomainReading::found($recordedExpiry, self::HANDLE),
        };
    }

    /** PV-331: confirmed, unless the name asks for an unconfirmed registrant. */
    public function readVerification(string $domain, string $registrantHandle): RegistrantVerification
    {
        return str_starts_with($domain, self::UNVERIFIED)
            ? new RegistrantVerification(false, null)
            : new RegistrantVerification(true, null);
    }

    public function changePrivacy(string $domain, WhoisPrivacy $privacy, ?string $contactEmail = null): JobOutcome
    {
        return str_starts_with($domain, self::PRIVACY_REFUSED) ? JobOutcome::needsStaff('privacy_refused') : JobOutcome::succeeded();
    }

    public function changeNameServers(string $domain, array $hosts): JobOutcome
    {
        foreach ($hosts as $host) {
            if (str_starts_with($host, self::NAMESERVER_REFUSED)) {
                return JobOutcome::failed('nameservers_refused');
            }
        }

        return JobOutcome::succeeded();
    }

    /** PV-328: staging only; a test name for a refused contact, and the timeout name. */
    public function changeContacts(string $domain, Registrant $registrant): JobOutcome
    {
        return match (true) {
            str_starts_with($domain, self::CONTACT_REFUSED) => JobOutcome::failed('contacts_refused'),
            str_starts_with($domain, self::TIMEOUT) => JobOutcome::retry('transport'),
            default => JobOutcome::succeeded(),
        };
    }

    public function transfer(TransferInRequest $request): JobOutcome
    {
        if (str_starts_with($request->domain, self::TAKEN)) {
            return JobOutcome::failed('registrar_refused');
        }
        if (str_starts_with($request->domain, self::TIMEOUT)) {
            return JobOutcome::retryUncertain('transport');
        }

        return JobOutcome::succeeded(self::reference($request->domain));
    }

    public function transferStatus(string $domain): TransferInStatus
    {
        return match (true) {
            // A simulated timeout never reached the simulator's registry.
            str_starts_with($domain, self::TIMEOUT), str_starts_with($domain, self::TAKEN) => TransferInStatus::notFound(),
            str_starts_with($domain, self::TRANSFER_REJECTED) => TransferInStatus::rejected(),
            str_starts_with($domain, self::TRANSFER_PENDING) => TransferInStatus::pending(),
            default => TransferInStatus::completed(new \DateTimeImmutable('+1 year', new \DateTimeZone('UTC'))),
        };
    }

    /** PV-301: the simulated transfer carries the privacy (PV-264), so there is nothing to set. */
    public function applyPrivacy(string $domain, WhoisPrivacy $privacy): ?JobOutcome
    {
        return null;
    }

    private static function reference(string $domain): string
    {
        return 'SIM-' . substr(hash('sha256', $domain), 0, 16);
    }

    public function setLock(string $domain, bool $locked): JobOutcome
    {
        return str_starts_with($domain, self::TIMEOUT) ? JobOutcome::retry('transport') : JobOutcome::succeeded();
    }

    public function authCode(string $domain): TransferCodeRead
    {
        if (str_starts_with($domain, self::TIMEOUT)) {
            return TransferCodeRead::problem(JobOutcome::retry('transport'));
        }

        return TransferCodeRead::code('Sim-' . bin2hex(random_bytes(8)));
    }

    public function transferOutStatus(string $domain): TransferOutStatus
    {
        return match (true) {
            str_starts_with($domain, self::TIMEOUT) => TransferOutStatus::problem(JobOutcome::retry('transport')),
            str_starts_with($domain, self::TRANSFER_OUT_PENDING) => TransferOutStatus::pending(),
            str_starts_with($domain, self::TRANSFER_OUT_GONE) => TransferOutStatus::gone(),
            default => TransferOutStatus::none(),
        };
    }
}
