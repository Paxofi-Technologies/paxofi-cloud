<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingSiteProbe;
use PaxofiCloud\Domain\Hosting\SiteCertificate;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Test sites only (THREAT-MODEL-HOSTING.md HO-39): a test domain's addresses
 * are the records saved in our own DNS pages, so pointing it can be tried. A
 * name starting with simulate-verified always points to the test server, and
 * one starting with simulate-nocert or simulate-verified-nocert never gets a
 * certificate.
 */
final readonly class SimulatedSiteProbe implements HostingSiteProbe
{
    public const string POINTS_HERE = 'simulate-verified';
    public const string NO_CERTIFICATE = '/^simulate-(?:verified-)?nocert/';

    public function __construct(private Repository $repository, private Clock $clock, string $appEnv)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('Simulated site checks are never used in production.');
        }
    }

    public function addresses(string $domain): array
    {
        if (str_starts_with($domain, self::POINTS_HERE)) {
            return [SimulatedHostingAccounts::ADDRESS];
        }

        return array_map(static fn (array $row): string => Row::string($row, 'content'), $this->repository->fetchAll(
            "SELECT DISTINCT r.content FROM dns_records r JOIN domains d ON d.id = r.domain_id
             WHERE d.name = :domain AND d.simulated = 1 AND r.name = '@' AND r.type IN ('A', 'AAAA')",
            ['domain' => $domain],
        ));
    }

    public function certificate(string $domain, string $address): SiteCertificate
    {
        return preg_match(self::NO_CERTIFICATE, $domain) === 1 ? SiteCertificate::notValid() : SiteCertificate::valid('Test certificate', $this->clock->now()->modify('+90 days'));
    }
}
