<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Dns\PowerDns;

use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Application\Domains\Dns\DnsWriteAction;
use PaxofiCloud\Application\Domains\Dns\DnsWriteGuard;
use PaxofiCloud\Application\Domains\Dns\OurNameServers;
use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Integration\Provider\ProviderCredentialSource;

/**
 * Our own authoritative DNS servers, through the PowerDNS HTTP API on the
 * hidden primary (ADR-003 rules 1, 5 and 6). The API is reached only over
 * the private network (DM-17), with the API key the provider worker loads
 * at the moment of use, and every call passes the DNS write guard first.
 *
 * Records go as structured rrsets, never as zone-file text (DM-14). Every
 * call is safe to repeat: creating a zone that exists, replacing a record
 * set with what it holds, and deleting a zone that is gone all succeed.
 * Outcomes carry fixed codes only; no response body is logged or returned.
 */
final readonly class PowerDnsZones implements DnsZones
{
    public const string PROVIDER = 'powerdns';
    /** The primary's one PowerDNS server, as the API names it. */
    private const string ZONES = '/servers/localhost/zones';
    private const string ZONE_FORMAT = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D';
    private const string NAME_FORMAT = '/^(\*|[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?)(\.[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?)*$/D';

    public function __construct(
        private ProviderTransport $transport,
        private ProviderEndpoint $endpoint,
        private ProviderCredentialSource $credentials,
        private string $credentialId,
        private DnsWriteGuard $guard,
    ) {
        if (!$endpoint->privateNetwork) {
            throw new \InvalidArgumentException('The PowerDNS API is reached only over the private network.');
        }
    }

    /**
     * The primary's API, behind TLS on a private host name (POWERDNS_API_URL,
     * for example https://pdns-api.internal.example.com/api/v1), with the key
     * in PowerDNS's own X-API-Key header and an optional internal CA file.
     */
    public static function endpoint(string $baseUrl, ?string $caFile = null): ProviderEndpoint
    {
        return new ProviderEndpoint($baseUrl, 'X-API-Key', '', 'application/json', privateNetwork: true, caFile: $caFile);
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function simulated(): bool
    {
        return false;
    }

    public function createZone(string $zone): JobOutcome
    {
        if (preg_match(self::ZONE_FORMAT, $zone) !== 1) {
            return JobOutcome::needsStaff('zone_invalid');
        }

        return $this->write(DnsWriteAction::CreateZone, ProviderRequest::post(self::ZONES, [
            'name' => $zone . '.',
            // A primary zone: PowerDNS notifies the public secondaries, which pick it up as autosecondaries (ADR-003 rule 2).
            'kind' => 'Master',
            // ADR-003 rule 2: the same branded name servers for every zone.
            'nameservers' => array_map(static fn (string $host): string => $host . '.', OurNameServers::HOSTS),
            'soa_edit_api' => 'DEFAULT',
        ]), static fn (int $status): ?JobOutcome => match ($status) {
            201 => JobOutcome::succeeded(),
            // The zone is already there: nothing to do.
            409 => JobOutcome::succeeded(),
            default => null,
        });
    }

    public function replaceRecordSet(string $zone, string $name, RecordType $type, array $records): JobOutcome
    {
        if (preg_match(self::ZONE_FORMAT, $zone) !== 1) {
            return JobOutcome::needsStaff('zone_invalid');
        }
        if ($name !== DnsRecord::APEX && preg_match(self::NAME_FORMAT, $name) !== 1) {
            return JobOutcome::needsStaff('record_set_mismatch');
        }
        $ttl = null;
        $contents = [];
        foreach ($records as $record) {
            // One record set has one name, one type and one TTL (DnsZoneStore keeps them equal).
            if ($record->name !== $name || $record->type !== $type || ($ttl !== null && $record->ttl !== $ttl)) {
                return JobOutcome::needsStaff('record_set_mismatch');
            }
            $ttl = $record->ttl;
            $contents[] = ['content' => $record->providerContent(), 'disabled' => false];
        }
        $rrset = ['name' => ($name === DnsRecord::APEX ? $zone : $name . '.' . $zone) . '.', 'type' => $type->value];
        $rrset += $contents === []
            ? ['changetype' => 'DELETE']
            : ['ttl' => $ttl, 'changetype' => 'REPLACE', 'records' => $contents];

        return $this->write(DnsWriteAction::ReplaceRecordSet, ProviderRequest::patch(self::ZONES . '/' . $zone, ['rrsets' => [$rrset]]), static fn (int $status): ?JobOutcome => match ($status) {
            204 => JobOutcome::succeeded(),
            // The zone is not there yet: the next attempt creates it first.
            404 => JobOutcome::retry('zone_missing'),
            default => null,
        });
    }

    public function deleteZone(string $zone): JobOutcome
    {
        if (preg_match(self::ZONE_FORMAT, $zone) !== 1) {
            return JobOutcome::needsStaff('zone_invalid');
        }

        return $this->write(DnsWriteAction::DeleteZone, ProviderRequest::delete(self::ZONES . '/' . $zone), static fn (int $status): ?JobOutcome => match ($status) {
            204 => JobOutcome::succeeded(),
            // Already gone.
            404 => JobOutcome::succeeded(),
            default => null,
        });
    }

    /** @param \Closure(int): ?JobOutcome $expected the outcome for the statuses this call expects, or null */
    private function write(DnsWriteAction $action, ProviderRequest $request, \Closure $expected): JobOutcome
    {
        if (!$this->guard->allows($action, self::PROVIDER)) {
            return JobOutcome::needsStaff('writes_disabled');
        }
        $credential = $this->credential();
        if ($credential === null) {
            return JobOutcome::needsStaff('credential_missing');
        }
        try {
            $response = $this->transport->send($this->endpoint->baseUrl, $request, $credential);
        } catch (TransportFailure) {
            return JobOutcome::retry('transport');
        }

        return $expected($response->status) ?? self::classify($response);
    }

    private function credential(): ?ProviderCredential
    {
        try {
            return $this->credentials->load($this->credentialId);
        } catch (\RuntimeException) {
            return null;
        }
    }

    private static function classify(ProviderResponse $response): JobOutcome
    {
        $status = $response->status;

        return match (true) {
            $status === 401, $status === 403 => JobOutcome::needsStaff('credential_invalid'),
            // PowerDNS refused the records as sent: the customer's to change (DM-14 should have caught it first).
            $status === 400, $status === 422 => JobOutcome::failed('dns_refused'),
            $status === 429 => JobOutcome::retry('rate_limited'),
            $status >= 500 && $status <= 599 => JobOutcome::retry('provider_error'),
            default => JobOutcome::needsStaff('unexpected_status'),
        };
    }
}
