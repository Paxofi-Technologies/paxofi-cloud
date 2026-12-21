<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

use PaxofiCloud\Application\Domains\Contacts\DomainContactChanger;
use PaxofiCloud\Application\Domains\TransferOut\DomainLocker;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Domains\TransferOut\TransferCodeRead;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutStatus;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Provisioning\TransferIn\DomainTransferrer;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInRequest;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInStatus;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/**
 * Puts the per-registrar switches in front of the workers' registrar calls
 * (THREAT-MODEL-OPERATING-SWITCHES.md OS-3, OS-9). Only the action the switch
 * names is held back; reads always pass, so a transfer or renewal already
 * under way can still be confirmed. A held-back write never reaches the
 * registrar and is never a refusal: the job is deferred with its attempt
 * given back, so it waits, and goes ahead by itself once the switch is on.
 */
final class SwitchedRegistrars
{
    public const string CODE = 'switched_off';
    /** OS-5: a held-back job is looked at again after this long; the attempt is given back, so it waits for as long as the switch is off. */
    public const int WAIT_SECONDS = 900;

    public static function renewer(DomainRenewer $inner, SwitchReader $switches): DomainRenewer
    {
        return new readonly class ($inner, $switches) implements DomainRenewer {
            public function __construct(private DomainRenewer $inner, private SwitchReader $switches)
            {
            }

            public function provider(): string
            {
                return $this->inner->provider();
            }

            public function simulated(): bool
            {
                return $this->inner->simulated();
            }

            public function renew(RenewalRequest $request): JobOutcome
            {
                return $this->switches->isOn(OperatingSwitch::Renewals, $this->inner->provider())
                    ? $this->inner->renew($request)
                    : JobOutcome::deferred(SwitchedRegistrars::CODE, SwitchedRegistrars::WAIT_SECONDS);
            }

            public function confirm(RenewalRequest $request): JobOutcome
            {
                return $this->inner->confirm($request);
            }
        };
    }

    public static function transferrer(DomainTransferrer $inner, SwitchReader $switches): DomainTransferrer
    {
        return new readonly class ($inner, $switches) implements DomainTransferrer {
            public function __construct(private DomainTransferrer $inner, private SwitchReader $switches)
            {
            }

            public function provider(): string
            {
                return $this->inner->provider();
            }

            public function simulated(): bool
            {
                return $this->inner->simulated();
            }

            public function transfer(TransferInRequest $request): JobOutcome
            {
                return $this->switches->isOn(OperatingSwitch::TransfersIn, $this->inner->provider())
                    ? $this->inner->transfer($request)
                    : JobOutcome::deferred(SwitchedRegistrars::CODE, SwitchedRegistrars::WAIT_SECONDS);
            }

            public function transferStatus(string $domain): TransferInStatus
            {
                return $this->inner->transferStatus($domain);
            }

            /** A transfer already sent finishes with the privacy the customer paid for; registrar writes still guard it. */
            public function applyPrivacy(string $domain, WhoisPrivacy $privacy): ?JobOutcome
            {
                return $this->inner->applyPrivacy($domain, $privacy);
            }
        };
    }

    public static function locker(DomainLocker $inner, SwitchReader $switches): DomainLocker
    {
        return new readonly class ($inner, $switches) implements DomainLocker {
            public function __construct(private DomainLocker $inner, private SwitchReader $switches)
            {
            }

            public function provider(): string
            {
                return $this->inner->provider();
            }

            public function simulated(): bool
            {
                return $this->inner->simulated();
            }

            /** Locking only makes a domain safer, so it is never held back; unlocking waits while the switch is off. */
            public function setLock(string $domain, bool $locked): JobOutcome
            {
                return $locked || $this->on() ? $this->inner->setLock($domain, $locked) : JobOutcome::deferred(SwitchedRegistrars::CODE, SwitchedRegistrars::WAIT_SECONDS);
            }

            public function authCode(string $domain): TransferCodeRead
            {
                return $this->on() ? $this->inner->authCode($domain) : TransferCodeRead::problem(JobOutcome::deferred(SwitchedRegistrars::CODE, SwitchedRegistrars::WAIT_SECONDS));
            }

            public function transferOutStatus(string $domain): TransferOutStatus
            {
                return $this->inner->transferOutStatus($domain);
            }

            private function on(): bool
            {
                return $this->switches->isOn(OperatingSwitch::TransfersOut, $this->inner->provider());
            }
        };
    }

    /** OS-1, PV-333: a contact change waits while its registrar's contact switch is off. */
    public static function contactChanger(DomainContactChanger $inner, SwitchReader $switches): DomainContactChanger
    {
        return new readonly class ($inner, $switches) implements DomainContactChanger {
            public function __construct(private DomainContactChanger $inner, private SwitchReader $switches)
            {
            }

            public function provider(): string
            {
                return $this->inner->provider();
            }

            public function simulated(): bool
            {
                return $this->inner->simulated();
            }

            public function changeContacts(string $domain, Registrant $registrant): JobOutcome
            {
                return $this->switches->isOn(OperatingSwitch::ContactChanges, $this->inner->provider())
                    ? $this->inner->changeContacts($domain, $registrant)
                    : JobOutcome::deferred(SwitchedRegistrars::CODE, SwitchedRegistrars::WAIT_SECONDS);
            }
        };
    }
}
