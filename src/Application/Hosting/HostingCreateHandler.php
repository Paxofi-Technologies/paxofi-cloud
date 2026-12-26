<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingDomainProofReader;
use PaxofiCloud\Application\Contracts\HostingDomainStore;
use PaxofiCloud\Application\Contracts\HostingServerPaused;
use PaxofiCloud\Application\Contracts\HostingServerStore;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Contracts\HostingServiceStore;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\ProvisioningHandler;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\HostingUserName;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;

/**
 * Creates the account of one paid hosting line (THREAT-MODEL-HOSTING.md HO-3,
 * HO-8 to HO-15). In order: the domain must be registered, still the
 * customer's or still proven; a server is chosen and written down with a
 * random user name; then the server is asked whether that user exists, the
 * account is created only when it does not, and the server is asked again.
 * Only that second answer makes the service active, so a lost answer never
 * makes two accounts.
 */
final readonly class HostingCreateHandler implements ProvisioningHandler
{
    private const int DOMAIN_WAIT_SECONDS = 60;
    /** While staff look at the registration there is nothing to hurry for. */
    private const int DOMAIN_STAFF_WAIT_SECONDS = 1800;
    private const int NAME_TRIES = 5;

    public function __construct(
        private HostingServiceStore $services,
        private HostingServerStore $servers,
        private HostingDomainStore $domains,
        private HostingDomainProofReader $proofs,
        private HostingAccounts $accounts,
        private HostingWriteGuard $guard,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
    }

    public function kind(): JobKind
    {
        return JobKind::HostingCreate;
    }

    public function run(ClaimedJob $job): JobOutcome
    {
        $line = $this->services->line($job->orderId, $job->lineNo);
        if ($line === null || $line->contactEmail === null) {
            return JobOutcome::needsStaff('line_missing');
        }
        try {
            $service = $this->services->forLine($job->orderId, $job->lineNo);
            if ($service === null) {
                $service = $this->notReady($line) ?? $this->reserve($job, $line);
                if ($service instanceof JobOutcome) {
                    return $service;
                }
            }

            return $service->state === ServiceState::Creating ? $this->create($line->contactEmail, $service) : JobOutcome::succeeded($service->id);
        } catch (HostingServerPaused $e) {
            return JobOutcome::deferred('server_paused', $e->seconds);
        } catch (HostingServerUnreadable $e) {
            // Reads only: create() handles the one call that may have done something.
            return self::unreadable($e, false);
        }
    }

    /** HO-10, HO-8: why the account cannot be made yet or at all, or null. */
    private function notReady(HostingServiceLine $line): ?JobOutcome
    {
        if ($line->source === DomainSource::Cart && $line->registration !== JobState::Succeeded) {
            return match ($line->registration) {
                // Refunded together with the domain (PV-33).
                JobState::Failed => JobOutcome::failed('domain_not_registered'),
                null => JobOutcome::needsStaff('line_missing'),
                JobState::NeedsStaff => JobOutcome::waiting('waiting_for_domain', self::DOMAIN_STAFF_WAIT_SECONDS),
                default => JobOutcome::waiting('waiting_for_domain', self::DOMAIN_WAIT_SECONDS),
            };
        }
        if ($line->source !== DomainSource::Outside) {
            return in_array($line->domain, $this->domains->owned($line->accountId, $this->clock->now()), true) ? null : JobOutcome::needsStaff('domain_not_active');
        }
        $proof = $this->domains->proof($line->accountId, $line->domain);
        $shown = $proof === null ? false : $this->proofs->shows(HostingDomainProof::recordName($line->domain), HostingDomainProof::recordValue($proof->token));

        return match ($shown) {
            true => null,
            false => JobOutcome::needsStaff('domain_unproven'),
            null => JobOutcome::retry('proof_no_answer'),
        };
    }

    /** HO-3, HO-12: the server and user name, written before anything is created. */
    private function reserve(ClaimedJob $job, HostingServiceLine $line): HostingService|JobOutcome
    {
        if (!$this->guard->allows()) {
            return JobOutcome::needsStaff('hosting_writes_off');
        }
        $server = $this->place($line->package);
        if ($server === null) {
            return JobOutcome::needsStaff('no_server_room');
        }
        for ($try = 0; $try < self::NAME_TRIES; $try++) {
            $userName = HostingUserName::random();
            if (!$this->accounts->userNameIsFree($server, $userName)) {
                continue;
            }
            $service = new HostingService(
                bin2hex(random_bytes(16)),
                $line->accountId,
                $job->orderId,
                $job->lineNo,
                $line->domain,
                $line->planId,
                $line->package,
                $line->cycle,
                $server->id,
                $userName,
                ServiceState::Creating,
                $this->accounts->simulated(),
            );
            $result = $this->services->reserve($service, $this->clock->now());
            if ($result === HostingServiceStore::RESERVED) {
                return $service;
            }
            if ($result === HostingServiceStore::DOMAIN_TAKEN) {
                return JobOutcome::needsStaff('already_hosted');
            }
        }

        return JobOutcome::retry('no_user_name');
    }

    /** The open server with room, the package and the lowest disk use. Our own count covers accounts made since the last reading. */
    private function place(string $package): ?HostingServer
    {
        $now = $this->clock->now();
        $ours = $this->services->liveCounts();
        $candidates = array_values(array_filter(
            $this->servers->all(),
            static fn (HostingServer $s): bool => $s->hasRoom($now) && $s->offers($package) && ($ours[$s->id] ?? 0) < $s->maxAccounts,
        ));
        usort($candidates, static fn (HostingServer $a, HostingServer $b): int => [$a->reading->diskPercent ?? 100, $a->id] <=> [$b->reading->diskPercent ?? 100, $b->id]);

        return $candidates[0] ?? null;
    }

    /** HO-14: ask, create only when the user does not exist, ask again. */
    private function create(string $contactEmail, HostingService $service): JobOutcome
    {
        $server = $this->servers->find($service->serverId);
        if ($server === null) {
            return JobOutcome::needsStaff('line_missing');
        }
        if ($service->simulated !== $this->accounts->simulated()) {
            return JobOutcome::needsStaff('simulated_mismatch');
        }
        $found = $this->accounts->find($server, $service->userName);
        if ($found === null) {
            if (!$this->guard->allows()) {
                return JobOutcome::needsStaff('hosting_writes_off');
            }
            $refused = false;
            try {
                $this->accounts->create($server, new NewHostingAccount($service->userName, $service->domain, $service->package, $contactEmail));
            } catch (HostingServerUnreadable $e) {
                if ($e->reason !== HostingServerUnreadable::REFUSED) {
                    return self::unreadable($e, true);
                }
                $refused = true;
            }
            try {
                $found = $this->accounts->find($server, $service->userName);
            } catch (HostingServerUnreadable|HostingServerPaused) {
                return JobOutcome::retryUncertain('account_unconfirmed');
            }
            if ($found === null) {
                return $refused ? JobOutcome::needsStaff('server_refused') : JobOutcome::retryUncertain('account_unconfirmed');
            }
        }
        if ($found->domain !== $service->domain || $found->package !== $service->package) {
            return JobOutcome::needsStaff('account_differs');
        }
        $now = $this->clock->now();
        if ($this->services->activate($service->id, $service->cycle->endsAfter($now), $now)) {
            $this->audit->record(AuditEventType::HOSTING_SERVICE_CREATED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $service->accountId, details: [
                'service' => $service->id,
                'server' => $server->id,
                'order_id' => $service->orderId,
                'line_no' => $service->lineNo,
                'simulated' => $service->simulated,
            ]);
        }

        return JobOutcome::succeeded($service->id);
    }

    private static function unreadable(HostingServerUnreadable $e, bool $mayHaveHappened): JobOutcome
    {
        $code = match ($e->reason) {
            HostingServerUnreadable::REFUSED => 'server_refused',
            HostingServerUnreadable::BAD_ANSWER => 'server_bad_answer',
            default => 'server_unreachable',
        };
        if ($e->reason === HostingServerUnreadable::REFUSED) {
            return JobOutcome::needsStaff($code);
        }

        return $mayHaveHappened ? JobOutcome::retryUncertain($code) : JobOutcome::retry($code);
    }
}
