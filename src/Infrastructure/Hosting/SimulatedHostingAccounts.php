<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Hosting\FoundHostingAccount;
use PaxofiCloud\Application\Hosting\NewHostingAccount;
use PaxofiCloud\Domain\Hosting\HostingApp;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\HostingUsage;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * The accounts of the staging hosting server, kept in our database
 * (THREAT-MODEL-HOSTING.md HO-6). To try the difficult cases, a domain
 * starting with simulate-lost is created but the answer is lost,
 * simulate-refused is refused, and simulate-differs gets another package.
 */
final readonly class SimulatedHostingAccounts implements HostingAccounts
{
    /** An address reserved for documentation: it belongs to nobody. */
    public const string ADDRESS = '203.0.113.10';
    public const string DOWN = 'simulate-down';
    public const string LOST = 'simulate-lost';
    public const string REFUSED = 'simulate-refused';
    public const string DIFFERS = 'simulate-differs';

    public function __construct(private Connection $connection, private Repository $repository, private Clock $clock, string $appEnv)
    {
        if ($appEnv === 'production') {
            throw new \LogicException('The simulated hosting server is never used in production.');
        }
    }

    public function simulated(): bool
    {
        return true;
    }

    public function count(HostingServer $server): int
    {
        return Row::int($this->repository->fetchAll('SELECT COUNT(*) AS n FROM hosting_simulated_accounts WHERE server_id = :server', ['server' => $server->id])[0] ?? [], 'n');
    }

    public function userNameIsFree(HostingServer $server, string $userName): bool
    {
        return $this->find($server, $userName) === null;
    }

    public function find(HostingServer $server, string $userName): ?FoundHostingAccount
    {
        self::answers($server);
        $row = $this->repository->fetchAll(
            'SELECT domain, package FROM hosting_simulated_accounts WHERE server_id = :server AND user_name = :user',
            ['server' => $server->id, 'user' => $userName],
        )[0] ?? null;

        return $row === null ? null : new FoundHostingAccount(Row::string($row, 'domain'), Row::string($row, 'package'));
    }

    public function create(HostingServer $server, NewHostingAccount $account): void
    {
        self::answers($server);
        if (str_starts_with($account->domain, self::REFUSED)
            || $this->repository->fetchAll('SELECT 1 AS taken FROM hosting_simulated_accounts WHERE server_id = :server AND domain = :domain', ['server' => $server->id, 'domain' => $account->domain]) !== []) {
            throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        }
        $this->connection->execute(
            'INSERT INTO hosting_simulated_accounts (server_id, user_name, domain, package, created_at) VALUES (:server, :user, :domain, :package, :at)',
            [
                'server' => $server->id,
                'user' => $account->userName,
                'domain' => $account->domain,
                'package' => str_starts_with($account->domain, self::DIFFERS) ? 'something_else' : $account->package,
                'at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            ],
        );
        if (str_starts_with($account->domain, self::LOST)) {
            throw new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
        }
    }

    public function usage(HostingServer $server, string $userName): HostingUsage
    {
        if ($this->find($server, $userName) === null) {
            throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        }
        // Made up, but the same each time for one account.
        $seed = (int) hexdec(substr(hash('sha256', $userName), 0, 7));

        return new HostingUsage(200 + $seed % 4_000, 10_240, 500 + $seed % 20_000, null, 1 + $seed % 6, 1 + $seed % 3, self::ADDRESS);
    }

    public function startCertificateCheck(HostingServer $server, string $userName): void
    {
        self::answers($server);
    }

    public function openLink(HostingServer $server, string $userName, HostingApp $app): string
    {
        if ($this->find($server, $userName) === null) {
            throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        }

        return sprintf('https://%s:2083/cpsess%d/login/?session=%s%%3a%s%s', $server->hostName, random_int(1_000_000_000, 9_999_999_999), $userName, bin2hex(random_bytes(16)), $app->whmApp() === null ? '' : '&app=' . $app->whmApp());
    }

    private static function answers(HostingServer $server): void
    {
        if (str_starts_with($server->hostName, self::DOWN)) {
            throw new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
        }
    }
}
