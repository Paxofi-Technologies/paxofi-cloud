<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Provisioning;

use PaxofiCloud\Application\Domains\NameServers\ClaimedNameServerChange;
use PaxofiCloud\Application\Domains\NameServers\NameServerHosts;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Provisioning\Registration\RegisteredDomain;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationStore;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * The registration handler's reads and its write (THREAT-MODEL-PROVISIONING.md
 * PV-17, PV-23, PV-395): the paid line with the invoice's frozen bill-to and the
 * account owner's email; and the `domains` row with its name servers, once per
 * order line.
 * The line's registrar is the newest failover move's, when there is one
 * (PV-318): order lines themselves are never edited.
 */
final readonly class MysqlRegistrationStore implements RegistrationStore
{
    /**
     * PV-318: the registrar a line is bought at now: the newest failover move,
     * else the line's own. `l` must be the order_lines alias.
     */
    public const string CURRENT_REGISTRAR = '(COALESCE((SELECT f.to_registrar FROM registration_failovers f
        WHERE f.order_id = l.order_id AND f.line_no = l.line_no ORDER BY f.id DESC LIMIT 1), l.registrar))';

    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    public function line(string $orderId, int $lineNo): ?RegistrationLine
    {
        $row = $this->repository->fetchAll(
            "SELECT l.domain, l.years, l.price_minor, o.account_id, i.currency,
                    " . self::CURRENT_REGISTRAR . " AS registrar,
                    CASE WHEN p.order_id IS NOT NULL THEN 'private' ELSE l.whois_privacy END AS whois_privacy,
                    i.bill_to_name, i.bill_to_company, i.bill_to_line1, i.bill_to_line2, i.bill_to_city, i.bill_to_region,
                    i.bill_to_postcode, i.bill_to_country, i.bill_to_phone,
                    (SELECT idn.email FROM account_members m JOIN identities idn ON idn.id = m.identity_id
                     WHERE m.account_id = o.account_id AND m.role = 'owner' ORDER BY m.created_at, idn.id LIMIT 1) AS owner_email
             FROM order_lines l
             LEFT JOIN order_line_privacy_changes p ON p.order_id = l.order_id AND p.line_no = l.line_no
             JOIN orders o ON o.id = l.order_id
             JOIN invoices i ON i.order_id = l.order_id
             WHERE l.order_id = :order_id AND l.line_no = :line_no",
            ['order_id' => $orderId, 'line_no' => $lineNo],
        )[0] ?? null;
        if ($row === null) {
            return null;
        }
        $currency = Currency::tryFrom(Row::string($row, 'currency'));
        if ($currency === null) {
            return null;
        }

        return new RegistrationLine(
            $orderId,
            $lineNo,
            Row::string($row, 'account_id'),
            Row::string($row, 'domain'),
            Row::int($row, 'years'),
            Row::int($row, 'price_minor'),
            $currency,
            Row::string($row, 'registrar'),
            Row::string($row, 'bill_to_name'),
            self::nullable($row, 'bill_to_company'),
            Row::string($row, 'bill_to_line1'),
            self::nullable($row, 'bill_to_line2'),
            Row::string($row, 'bill_to_city'),
            Row::string($row, 'bill_to_region'),
            self::nullable($row, 'bill_to_postcode'),
            Row::string($row, 'bill_to_country'),
            Row::string($row, 'bill_to_phone'),
            self::nullable($row, 'owner_email'),
            WhoisPrivacy::ofStored(self::nullable($row, 'whois_privacy')),
        );
    }

    public function nameHeld(string $name): bool
    {
        return $this->repository->fetchAll('SELECT 1 AS held FROM domains d WHERE d.name = :name
                AND NOT EXISTS (SELECT 1 FROM dns_zone_departures z WHERE z.domain_id = d.id) LIMIT 1', ['name' => $name]) !== [];
    }

    public function failedOverFrom(string $orderId, int $lineNo): array
    {
        $rows = $this->repository->fetchAll(
            'SELECT from_registrar FROM registration_failovers WHERE order_id = :order_id AND line_no = :line_no ORDER BY id',
            ['order_id' => $orderId, 'line_no' => $lineNo],
        );

        return array_map(static fn (array $row): string => Row::string($row, 'from_registrar'), $rows);
    }

    public function recordFailover(string $orderId, int $lineNo, string $from, string $to, int $costMinor, \DateTimeImmutable $at): bool
    {
        // PV-318: the unique keys refuse a second move away from $from, or back to a registrar the line has been at.
        try {
            $this->connection->execute(
                'INSERT INTO registration_failovers (order_id, line_no, from_registrar, to_registrar, cost_minor, moved_at)
                 VALUES (:order_id, :line_no, :from_registrar, :to_registrar, :cost_minor, :moved_at)',
                [
                    'order_id' => $orderId,
                    'line_no' => $lineNo,
                    'from_registrar' => $from,
                    'to_registrar' => $to,
                    'cost_minor' => $costMinor,
                    'moved_at' => self::utc($at),
                ],
            );
        } catch (\RuntimeException $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062) {
                    return false;
                }
            }
            throw $e;
        }

        return true;
    }

    public function record(RegisteredDomain $domain): void
    {
        // PV-23: the unique order line makes a second record a no-op. A plain INSERT: ON DUPLICATE KEY UPDATE needs the
        // UPDATE privilege, which the runtime user does not have on `domains` (PV-T43).
        try {
            $this->connection->execute(
                'INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                 VALUES (:id, :account_id, :order_id, :line_no, :name, :registrar, :ref, :simulated, :registered, :expires)',
                [
                    'id' => $domain->id,
                    'account_id' => $domain->accountId,
                    'order_id' => $domain->orderId,
                    'line_no' => $domain->lineNo,
                    'name' => $domain->name,
                    'registrar' => $domain->registrar,
                    'ref' => $domain->providerRef,
                    'simulated' => $domain->simulated ? 1 : 0,
                    'registered' => self::utc($domain->registeredAt),
                    'expires' => self::utc($domain->expiresAt),
                ],
            );
        } catch (\RuntimeException $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === 1062 && str_contains($cause->getMessage(), 'uq_domains_line')) {
                    // A crash after the first record may have come before its name servers were written.
                    $this->recordNameServers($domain);

                    return;
                }
            }
            throw $e;
        }
        $this->recordNameServers($domain);
    }

    /**
     * PV-395, PV-396: the domain's first name server change, asked for by the
     * system: done when the registration set them, else queued for the
     * provider worker. Written once, and never after any other change.
     */
    private function recordNameServers(RegisteredDomain $domain): void
    {
        if ($domain->ourNameServers === null) {
            return;
        }
        $at = self::utc($domain->registeredAt);
        $this->connection->execute(
            'INSERT INTO domain_nameserver_changes (id, domain_id, account_id, nameservers, actor_id, requested_at, state, attempts, next_attempt_at, state_changed_at)
             SELECT :id, d.id, d.account_id, :hosts, :actor, :at, :state, 0, :next, :changed FROM domains d
             WHERE d.order_id = :order_id AND d.line_no = :line_no
               AND NOT EXISTS (SELECT 1 FROM domain_nameserver_changes c WHERE c.domain_id = d.id)',
            [
                'id' => bin2hex(random_bytes(16)),
                'hosts' => NameServerHosts::join($domain->ourNameServers),
                'actor' => ClaimedNameServerChange::SYSTEM,
                'at' => $at,
                'state' => ($domain->nameServersSet ? JobState::Succeeded : JobState::Queued)->value,
                'next' => $domain->nameServersSet ? null : $at,
                'changed' => $at,
                'order_id' => $domain->orderId,
                'line_no' => $domain->lineNo,
            ],
        );
    }

    /** @param array<string, mixed> $row */
    private static function nullable(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
