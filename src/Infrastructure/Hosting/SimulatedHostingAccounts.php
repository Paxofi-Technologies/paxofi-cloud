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
use PaxofiCloud\Domain\Hosting\HostedMail;
use PaxofiCloud\Domain\Hosting\HostingApp;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\HostingUsage;
use PaxofiCloud\Domain\Hosting\PackageLimits;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * The accounts of the staging hosting server, kept in our database
 * (THREAT-MODEL-HOSTING.md HO-6). To try the difficult cases, a domain
 * starting with simulate-lost is created but the answer is lost,
 * simulate-refused is refused, and simulate-differs gets another package. One
 * starting with simulate-full uses more than the smallest package allows, and
 * one starting with simulate-websites has two extra websites.
 */
final readonly class SimulatedHostingAccounts implements HostingAccounts
{
    /** An address reserved for documentation: it belongs to nobody. */
    public const string ADDRESS = '203.0.113.10';
    public const string DOWN = 'simulate-down';
    public const string LOST = 'simulate-lost';
    public const string REFUSED = 'simulate-refused';
    public const string DIFFERS = 'simulate-differs';
    public const string FULL = 'simulate-full';
    public const string WEBSITES = 'simulate-websites';
    /** Disk space in MB, and websites besides the first (null: no limit). */
    private const array PACKAGES = [
        'cloud_start' => [10_240, 0],
        'cloud_grow' => [15_360, 2],
        'cloud_business' => [30_720, 9],
        'cloud_max' => [61_440, 24],
        'paxofi_starter' => [10_240, 0],
        'paxofi_business' => [51_200, null],
        'paxofi_pro' => [102_400, null],
    ];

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
            'SELECT domain, package, suspend_reason FROM hosting_simulated_accounts WHERE server_id = :server AND user_name = :user',
            ['server' => $server->id, 'user' => $userName],
        )[0] ?? null;

        return $row === null ? null : new FoundHostingAccount(Row::string($row, 'domain'), Row::string($row, 'package'), is_string($row['suspend_reason'] ?? null) ? $row['suspend_reason'] : null);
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
        $account = $this->find($server, $userName) ?? throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        // Made up, but the same each time for one account.
        $seed = (int) hexdec(substr(hash('sha256', $userName), 0, 7));

        return new HostingUsage((str_starts_with($account->domain, self::FULL) ? 20_000 : 200) + $seed % 4_000, self::PACKAGES[$account->package][0] ?? null, 500 + $seed % 20_000, null, 1 + $seed % 6, 1 + $seed % 3, self::ADDRESS, str_starts_with($account->domain, self::WEBSITES) ? 2 : 0);
    }

    public function mail(HostingServer $server, string $userName, string $domain): HostedMail
    {
        self::answers($server);

        // Looks like a key and is the same each time, but no private key belongs to it.
        return new HostedMail(self::ADDRESS, 'v=DKIM1; k=rsa; p=' . base64_encode(str_repeat(hash('sha256', $userName . $domain, true), 9)) . ';');
    }

    public function packageLimits(HostingServer $server, string $package): PackageLimits
    {
        self::answers($server);

        [$disk, $extra] = self::PACKAGES[$package] ?? throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);

        return new PackageLimits($disk, null, null, null, $extra);
    }

    public function changePackage(HostingServer $server, string $userName, string $package): void
    {
        $account = $this->find($server, $userName);
        if ($account === null || !isset(self::PACKAGES[$package])) {
            throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        }
        $this->connection->execute(
            'UPDATE hosting_simulated_accounts SET package = :package WHERE server_id = :server AND user_name = :user',
            ['package' => $package, 'server' => $server->id, 'user' => $userName],
        );
        if (str_starts_with($account->domain, self::LOST)) {
            throw new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
        }
    }

    public function suspend(HostingServer $server, string $userName, string $reason): void
    {
        $this->setReason($server, $userName, $reason);
    }

    public function unsuspend(HostingServer $server, string $userName): void
    {
        $this->setReason($server, $userName, null);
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

    private function setReason(HostingServer $server, string $userName, ?string $reason): void
    {
        $account = $this->find($server, $userName) ?? throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        $this->connection->execute(
            'UPDATE hosting_simulated_accounts SET suspend_reason = :reason WHERE server_id = :server AND user_name = :user',
            ['reason' => $reason, 'server' => $server->id, 'user' => $userName],
        );
        if (str_starts_with($account->domain, self::LOST)) {
            throw new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
        }
    }

    private static function answers(HostingServer $server): void
    {
        if (str_starts_with($server->hostName, self::DOWN)) {
            throw new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
        }
    }
}
