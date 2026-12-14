<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Simulated;

use PaxofiCloud\Application\Domains\NameServers\DomainNameServerChanger;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyChanger;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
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
 */
final readonly class SimulatedRegistrar implements DomainRegistrar, DomainPrivacyChanger, DomainRenewer, DomainNameServerChanger
{
    public const string NAMESERVER_REFUSED = 'simulate-refused';
    public const string PRIVACY_REFUSED = 'simulate-privacy-refused-';
    public const string TAKEN = 'simulate-taken-';
    public const string TIMEOUT = 'simulate-timeout-';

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

    private static function reference(string $domain): string
    {
        return 'SIM-' . substr(hash('sha256', $domain), 0, 16);
    }
}
