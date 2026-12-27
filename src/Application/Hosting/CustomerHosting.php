<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingLinkSealer;
use PaxofiCloud\Application\Contracts\HostingOpeningStore;
use PaxofiCloud\Application\Contracts\HostingReadingStore;
use PaxofiCloud\Application\Contracts\HostingServiceStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Domains\Dns\DnsEditPlan;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyStore;
use PaxofiCloud\Domain\Hosting\HostingApp;
use PaxofiCloud\Domain\Hosting\RenewalReminder;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Hosting\StopCause;

/**
 * My hosting (THREAT-MODEL-HOSTING.md HO-16, HO-18, HO-33). The caller has
 * checked the session and `hosting.view` or `hosting.manage`. The web tier
 * never calls a server: it leaves a request for the provider worker and hands
 * the sealed answer, once, to the browser that holds the key.
 */
final readonly class CustomerHosting
{
    public const int OPENS_PER_MINUTE = 10;
    /** A sealed link is given out for this long after it was made, and a request answered for this long after it was left. */
    public const int LINK_SECONDS = 60;
    /** Past this many domains the page shows the records to set instead of the button. */
    private const int DOMAINS_READ = 500;
    private const string ID = '/^[a-f0-9]{32}$/D';

    public function __construct(
        private HostingServiceStore $services,
        private HostingOpeningStore $openings,
        private HostingLinkSealer $sealer,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private Clock $clock,
        private HostingReadingStore $readings,
        private DomainPrivacyStore $domains,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function overview(string $accountId): array
    {
        $services = $this->services->listFor($accountId);
        if ($services === []) {
            return [];
        }
        $now = $this->clock->now();
        $readings = $this->readings->forAccount($accountId);
        $ours = [];
        foreach ($this->domains->forAccount($accountId, self::DOMAINS_READ, 0) as $domain) {
            if (DnsEditPlan::answersFor($domain, $now)) {
                $ours[$domain->name] = $domain->id;
            }
        }

        return array_map(static fn (array $s): array => [
            // HO-82, HO-85: until when the files are kept, and whether the hosting can still come back.
            'deleted_at' => $s['removed_at']?->format(\DATE_ATOM),
            'closure' => $s['closure'] === null ? null : [
                'kept_until' => $s['closure']['kept_until']->format(\DATE_ATOM),
                'pay_until' => $s['closure']['pay_until']?->format(\DATE_ATOM),
                'comeback' => $s['closure']['comeback'],
                'can_ask' => in_array($s['closure']['comeback'], [null, HostingRenewal::MAKING], true) && $s['stop_cause'] === null && ($s['closure']['held'] || $s['closure']['kept_until'] > $now),
            ],
            'paid_until' => $s['paid_until']?->format(\DATE_ATOM),
            // HO-49: the paid period is over and the renewal is not paid.
            'overdue' => $s['renewal'] !== null && $s['state'] !== ServiceState::Terminated->value && $s['paid_until'] !== null && $s['paid_until'] <= $now,
            // HO-72: when it is suspended if the renewal stays unpaid, with any time staff gave.
            'suspends_on' => $s['renewal'] !== null && $s['renews'] && $s['state'] === ServiceState::Active->value ? $s['paid_until']?->modify('+' . (RenewalReminder::SUSPEND_DAYS + $s['extra_days']) . ' days')->format(\DATE_ATOM) : null,
            // HO-70: why staff stopped it, in the words of the email.
            'stop_text' => $s['stop_cause'] === null ? null : StopCause::tryFrom($s['stop_cause'])?->words(),
            // HO-56: renewal can be turned off and on until the period ends.
            'can_choose_renewal' => in_array($s['state'], [ServiceState::Active->value, ServiceState::Suspended->value], true) && $s['paid_until'] !== null && $s['paid_until'] > $now,
            // HO-38: set when we answer the domain's DNS, so its records can be set from here.
            'dns_domain_id' => $s['state'] === ServiceState::Active->value ? ($ours[$s['domain']] ?? null) : null,
        ] + $s + (($readings[$s['id'] ?? ''] ?? null)?->toArray($now) ?? ['usage' => null, 'site' => null]), $services);
    }

    /**
     * @param array<array-key, mixed> $input service_id, app
     * @return array{request: string, key: string}
     * @throws HostingOpenRefused
     */
    public function open(string $identityId, string $accountId, ClientContext $client, array $input): array
    {
        $serviceId = $input['service_id'] ?? null;
        $app = is_string($input['app'] ?? null) ? HostingApp::tryFrom($input['app']) : null;
        if (count($input) !== 2 || !is_string($serviceId) || preg_match(self::ID, $serviceId) !== 1 || $app === null) {
            throw new HostingOpenRefused(HostingOpenRefused::MALFORMED);
        }
        $retry = $this->limiter->hit('hosting:open:' . $identityId, self::OPENS_PER_MINUTE, 60);
        if ($retry > 0) {
            throw new HostingOpenRefused(HostingOpenRefused::TOO_MANY, $retry);
        }
        $service = $this->services->find($accountId, $serviceId);
        if ($service === null || $service->state !== ServiceState::Active) {
            $reason = $service === null ? HostingOpenRefused::NOT_FOUND : HostingOpenRefused::NOT_ACTIVE;
            $this->audit->record(AuditEventType::HOSTING_OPEN_REFUSED, AuditEvent::FAILURE, $client, $identityId, $accountId, ['service' => $serviceId, 'reason' => $reason]);
            throw new HostingOpenRefused($reason);
        }
        $key = $this->sealer->newKey();
        $id = bin2hex(random_bytes(16));
        $this->openings->add(new HostingOpening($id, $service->id, $accountId, $identityId, $app, $key['public'], $this->clock->now()));

        // The secret half goes to the browser and is not kept here.
        return ['request' => $id, 'key' => $key['secret']];
    }

    /**
     * @param array<array-key, mixed> $input request, key
     * @return array{state: 'waiting'|'ready'|'failed', url: ?string, code: ?string}
     * @throws HostingOpenRefused
     */
    public function result(string $identityId, string $accountId, ClientContext $client, #[\SensitiveParameter] array $input): array
    {
        $id = $input['request'] ?? null;
        $key = $input['key'] ?? null;
        if (count($input) !== 2 || !is_string($id) || preg_match(self::ID, $id) !== 1 || !is_string($key) || strlen($key) > 64) {
            throw new HostingOpenRefused(HostingOpenRefused::MALFORMED);
        }
        $opening = $this->openings->find($identityId, $accountId, $id);
        $age = $opening === null ? 0 : $this->clock->now()->getTimestamp() - ($opening->answeredAt ?? $opening->requestedAt)->getTimestamp();
        if ($opening === null || $age >= self::LINK_SECONDS) {
            return ['state' => 'failed', 'url' => null, 'code' => 'expired'];
        }
        if ($opening->answeredAt === null) {
            return ['state' => 'waiting', 'url' => null, 'code' => null];
        }
        $url = null;
        if ($opening->sealedLink !== null) {
            $url = $this->sealer->open($key, $opening->sealedLink);
            if ($url === null) {
                // Not the browser that asked: the answer stays for the one that did.
                throw new HostingOpenRefused(HostingOpenRefused::NOT_FOUND);
            }
        }
        if (!$this->openings->delete($opening->id)) {
            return ['state' => 'failed', 'url' => null, 'code' => 'expired'];
        }
        if ($url === null) {
            return ['state' => 'failed', 'url' => null, 'code' => $opening->code];
        }
        // HO-16: who opened which service, never the link.
        $this->audit->record(AuditEventType::HOSTING_OPENED, AuditEvent::SUCCESS, $client, $identityId, $accountId, ['service' => $opening->serviceId, 'app' => $opening->app->value]);

        return ['state' => 'ready', 'url' => $url, 'code' => null];
    }
}
