<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\HostingReadingStore;
use PaxofiCloud\Application\Hosting\DueHostingReading;
use PaxofiCloud\Application\Hosting\HostingReading;
use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Hosting\HostedSite;
use PaxofiCloud\Domain\Hosting\HostingUsage;
use PaxofiCloud\Domain\Hosting\SiteCertificate;
use PaxofiCloud\Domain\Hosting\SiteDns;
use PaxofiCloud\Infrastructure\Persistence\Row;

/** MySQL hosting readings (migrations 0081 and 0087; THREAT-MODEL-HOSTING.md HO-19, HO-36, HO-79, HO-80). */
final readonly class MysqlHostingReadingStore implements HostingReadingStore
{
    private const string SELECT = 'SELECT s.id, s.server_id, s.user_name, s.domain, s.activated_at, r.* FROM hosting_services s LEFT JOIN hosting_service_readings r ON r.service_id = s.id';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function due(\DateTimeImmutable $now, bool $simulated): ?DueHostingReading
    {
        $row = $this->repository->fetchAll(
            self::SELECT . " WHERE s.state = 'active' AND s.simulated = :simulated AND (r.next_at IS NULL OR r.next_at <= :now) ORDER BY r.next_at, s.activated_at, s.id LIMIT 1",
            ['simulated' => $simulated ? 1 : 0, 'now' => self::utc($now)],
        )[0] ?? null;

        return $row === null ? null : new DueHostingReading(
            Row::string($row, 'id'),
            Row::string($row, 'server_id'),
            Row::string($row, 'user_name'),
            Row::string($row, 'domain'),
            self::time($row, 'activated_at') ?? $now,
            self::map($row),
        );
    }

    public function save(string $serviceId, HostingReading $reading): void
    {
        $usage = $reading->usage;
        $certificate = $reading->certificate;
        $this->connection->execute(
            'INSERT INTO hosting_service_readings (service_id, next_at, usage_tried_at, usage_code, usage_read_at, disk_used_mb, disk_limit_mb, bandwidth_used_mb, bandwidth_limit_mb,
                mailboxes, databases_used, address, dns, dns_checked_at, certificate, certificate_issuer, certificate_expires_at, certificate_checked_at, certificate_asked_at,
                extra_domains, mail_sender, mail_key)
             VALUES (:service, :next, :tried, :code, :read, :disk, :disk_limit, :bandwidth, :bandwidth_limit, :mailboxes, :databases, :address, :dns, :dns_at, :certificate, :issuer, :expires, :certificate_at, :asked, :extra, :mail_sender, :mail_key) AS new
             ON DUPLICATE KEY UPDATE next_at = new.next_at, usage_tried_at = new.usage_tried_at, usage_code = new.usage_code, usage_read_at = new.usage_read_at,
                disk_used_mb = new.disk_used_mb, disk_limit_mb = new.disk_limit_mb, bandwidth_used_mb = new.bandwidth_used_mb, bandwidth_limit_mb = new.bandwidth_limit_mb,
                mailboxes = new.mailboxes, databases_used = new.databases_used, address = new.address, dns = new.dns,
                dns_checked_at = new.dns_checked_at, certificate = new.certificate, certificate_issuer = new.certificate_issuer, certificate_expires_at = new.certificate_expires_at,
                certificate_checked_at = new.certificate_checked_at, certificate_asked_at = new.certificate_asked_at,
                extra_domains = new.extra_domains, mail_sender = new.mail_sender, mail_key = new.mail_key',
            [
                'service' => $serviceId,
                'next' => self::utc($reading->nextAt),
                'tried' => self::utc($reading->usageTriedAt),
                'code' => $reading->usageCode,
                'read' => $usage === null ? null : self::utc($reading->usageReadAt),
                'disk' => $usage?->diskMb,
                'disk_limit' => $usage?->diskLimitMb,
                'bandwidth' => $usage?->bandwidthMb,
                'bandwidth_limit' => $usage?->bandwidthLimitMb,
                'mailboxes' => $usage?->mailboxes,
                'databases' => $usage?->databases,
                'address' => $usage?->address,
                'dns' => $reading->dns?->value,
                'dns_at' => $reading->dns === null ? null : self::utc($reading->dnsCheckedAt),
                'certificate' => $certificate?->state,
                'issuer' => $certificate?->issuer,
                'expires' => self::utc($certificate?->expiresAt),
                'certificate_at' => $certificate === null ? null : self::utc($reading->certificateCheckedAt),
                'asked' => self::utc($reading->certificateAskedAt),
                'extra' => $usage?->extraDomains,
                'mail_sender' => $usage === null ? null : $reading->mail?->sender,
                'mail_key' => $usage === null ? null : $reading->mail?->key,
            ],
        );
    }

    public function forAccount(string $accountId): array
    {
        $readings = [];
        foreach ($this->repository->fetchAll(self::SELECT . " WHERE s.account_id = :account AND s.state = 'active' AND r.service_id IS NOT NULL", ['account' => $accountId]) as $row) {
            $reading = self::map($row);
            if ($reading !== null) {
                $readings[Row::string($row, 'id')] = $reading;
            }
        }

        return $readings;
    }

    public function site(string $accountId, string $domain): ?HostedSite
    {
        $row = $this->repository->fetchAll(
            "SELECT r.address, r.mail_sender, r.mail_key FROM hosting_services s JOIN hosting_service_readings r ON r.service_id = s.id WHERE s.live_domain = :domain AND s.account_id = :account AND s.state = 'active'",
            ['domain' => $domain, 'account' => $accountId],
        )[0] ?? [];

        return is_string($row['address'] ?? null) ? new HostedSite($row['address'], self::mail($row)) : null;
    }

    public function checkBy(string $accountId, string $domain, \DateTimeImmutable $at): void
    {
        $this->connection->execute(
            "UPDATE hosting_service_readings r JOIN hosting_services s ON s.id = r.service_id SET r.next_at = LEAST(r.next_at, :at)
             WHERE s.live_domain = :domain AND s.account_id = :account AND s.state = 'active'",
            ['at' => self::utc($at), 'domain' => $domain, 'account' => $accountId],
        );
    }

    /** @param array<string, mixed> $row */
    private static function map(array $row): ?HostingReading
    {
        $next = self::time($row, 'next_at');
        if ($next === null) {
            return null;
        }
        $limit = static fn (string $key): ?int => ($row[$key] ?? null) === null ? null : Row::int($row, $key);
        $expires = self::time($row, 'certificate_expires_at');
        $issuer = is_string($row['certificate_issuer'] ?? null) ? $row['certificate_issuer'] : null;

        return new HostingReading(
            $next,
            self::time($row, 'usage_tried_at'),
            is_string($row['usage_code'] ?? null) ? $row['usage_code'] : null,
            ($row['usage_read_at'] ?? null) === null ? null : new HostingUsage(
                Row::int($row, 'disk_used_mb'),
                $limit('disk_limit_mb'),
                Row::int($row, 'bandwidth_used_mb'),
                $limit('bandwidth_limit_mb'),
                Row::int($row, 'mailboxes'),
                Row::int($row, 'databases_used'),
                Row::string($row, 'address'),
                $limit('extra_domains'),
            ),
            self::time($row, 'usage_read_at'),
            is_string($row['dns'] ?? null) ? SiteDns::from($row['dns']) : null,
            self::time($row, 'dns_checked_at'),
            match ($row['certificate'] ?? null) {
                SiteCertificate::VALID => $expires === null ? null : SiteCertificate::valid($issuer, $expires),
                SiteCertificate::NOT_VALID => SiteCertificate::notValid(),
                SiteCertificate::UNREACHABLE => SiteCertificate::unreachable(),
                default => null,
            },
            self::time($row, 'certificate_checked_at'),
            self::time($row, 'certificate_asked_at'),
            self::mail($row),
        );
    }

    /** @param array<string, mixed> $row */
    private static function mail(array $row): ?HostedMail
    {
        return is_string($row['mail_sender'] ?? null) ? new HostedMail($row['mail_sender'], is_string($row['mail_key'] ?? null) ? $row['mail_key'] : null) : null;
    }

    /** @param array<string, mixed> $row */
    private static function time(array $row, string $key): ?\DateTimeImmutable
    {
        return is_string($row[$key] ?? null) ? new \DateTimeImmutable($row[$key], new \DateTimeZone('UTC')) : null;
    }

    /** @return ($time is null ? null : string) */
    private static function utc(?\DateTimeImmutable $time): ?string
    {
        return $time?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
