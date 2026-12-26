<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Whm;

use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Hosting\FoundHostingAccount;
use PaxofiCloud\Application\Hosting\NewHostingAccount;
use PaxofiCloud\Domain\Hosting\HostingApp;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\HostingUsage;
use PaxofiCloud\Domain\Hosting\PackageLimits;
use PaxofiCloud\Domain\Hosting\ServerReading;

/** The accounts of a real WHM server (THREAT-MODEL-HOSTING.md HO-12 to HO-22, HO-75, HO-76). */
final readonly class WhmHostingAccounts implements HostingAccounts
{
    private const string USER = '/^[a-z][a-z0-9]{7}$/D';
    private const int BYTES_PER_MB = 1_048_576;

    public function __construct(private WhmClient $client)
    {
    }

    public function simulated(): bool
    {
        return false;
    }

    public function userNameIsFree(HostingServer $server, string $userName): bool
    {
        try {
            $this->client->call($server, 'verify_new_username', ['user' => self::user($userName)]);
        } catch (HostingServerUnreadable $e) {
            if ($e->reason === HostingServerUnreadable::REFUSED) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    public function find(HostingServer $server, string $userName): ?FoundHostingAccount
    {
        $row = $this->account($server, $userName);
        if ($row === null) {
            return null;
        }
        $reason = null;
        if (WhmValue::flag($row, 'suspended')) {
            $reason = is_string($row['suspendreason'] ?? null) ? substr($row['suspendreason'], 0, 255) : '';
        }

        return new FoundHostingAccount(strtolower(WhmValue::text($row, 'domain')), WhmValue::text($row, 'plan'), $reason);
    }

    public function create(HostingServer $server, NewHostingAccount $account): void
    {
        // HO-13, HO-15: no password, and nothing that gives more than the package does.
        $this->client->call($server, 'createacct', [
            'username' => self::user($account->userName),
            'domain' => $account->domain,
            'plan' => self::package($account->package),
            'contactemail' => $account->contactEmail,
            'showpass' => 'n',
            'forcedns' => 0,
            'reseller' => 0,
            'hasshell' => 0,
        ]);
    }

    public function usage(HostingServer $server, string $userName): HostingUsage
    {
        $row = $this->account($server, $userName) ?? throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        [$traffic, $trafficLimit] = $this->traffic($server, $userName);
        $counts = $this->counts($server, $userName);

        return self::accepted(static fn (): HostingUsage => new HostingUsage(
            WhmValue::number($row, 'diskused', 'M'),
            WhmValue::limit($row, 'disklimit', 'M'),
            $traffic,
            $trafficLimit,
            $counts['emailaccounts'],
            $counts['mysqldatabases'],
            WhmValue::text($row, 'ip'),
        ));
    }

    public function packageLimits(HostingServer $server, string $package): PackageLimits
    {
        foreach (WhmValue::rows($this->client->call($server, 'listpkgs', ['want' => 'creatable']), 'pkg') as $row) {
            if (($row['name'] ?? null) === $package) {
                return self::accepted(static fn (): PackageLimits => new PackageLimits(
                    WhmValue::limit($row, 'QUOTA'),
                    WhmValue::limit($row, 'BWLIMIT'),
                    WhmValue::limit($row, 'MAXPOP'),
                    WhmValue::limit($row, 'MAXSQL'),
                ));
            }
        }

        throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
    }

    public function changePackage(HostingServer $server, string $userName, string $package): void
    {
        $this->client->call($server, 'changepackage', ['user' => self::user($userName), 'pkg' => self::package($package)]);
    }

    public function suspend(HostingServer $server, string $userName, string $reason): void
    {
        // disallowun=0: our token, which is not root, must be able to bring it back.
        $this->client->call($server, 'suspendacct', ['user' => self::user($userName), 'reason' => $reason, 'disallowun' => 0]);
    }

    public function unsuspend(HostingServer $server, string $userName): void
    {
        $this->client->call($server, 'unsuspendacct', ['user' => self::user($userName)]);
    }

    public function startCertificateCheck(HostingServer $server, string $userName): void
    {
        $this->client->call($server, 'start_autossl_check_for_one_user', ['username' => self::user($userName)]);
    }

    public function openLink(HostingServer $server, string $userName, HostingApp $app): string
    {
        $data = $this->client->call($server, 'create_user_session', [
            'user' => self::user($userName),
            'service' => 'cpaneld',
            'preferred_domain' => $server->hostName,
        ] + ($app->whmApp() === null ? [] : ['app' => $app->whmApp()]));
        $link = $data['url'] ?? null;

        return is_string($link) && $link !== '' ? $link : throw WhmValue::bad();
    }

    /**
     * HO-75: `listaccts` for exactly this user name. An empty list says clearly that there is no such account;
     * `accountsummary` answers an error, which could also mean something else.
     *
     * @return array<array-key, mixed>|null
     */
    private function account(HostingServer $server, string $userName): ?array
    {
        $rows = WhmValue::rows($this->client->call($server, 'listaccts', ['searchtype' => 'user', 'searchmethod' => 'exact', 'search' => self::user($userName)]), 'acct');
        if ($rows === []) {
            return null;
        }
        if (count($rows) !== 1 || ($rows[0]['user'] ?? null) !== $userName) {
            throw WhmValue::bad();
        }

        return $rows[0];
    }

    /** @return array{0: int, 1: ?int} this month's traffic and its limit, in MB; an account not in the list has had none */
    private function traffic(HostingServer $server, string $userName): array
    {
        $rows = WhmValue::rows($this->client->call($server, 'showbw', ['searchtype' => 'user', 'search' => '^' . self::user($userName) . '$']), 'acct');
        if ($rows === []) {
            return [0, null];
        }
        if (count($rows) !== 1 || ($rows[0]['user'] ?? null) !== $userName) {
            throw WhmValue::bad();
        }
        // No limit is written as 0 here: a plan without any traffic does not exist.
        $limit = WhmValue::limit($rows[0], 'limit');

        return [intdiv(WhmValue::number($rows[0], 'totalbytes') + self::BYTES_PER_MB - 1, self::BYTES_PER_MB), $limit === null || $limit === 0 ? null : intdiv($limit, self::BYTES_PER_MB)];
    }

    /** @return array{emailaccounts: int, mysqldatabases: int} */
    private function counts(HostingServer $server, string $userName): array
    {
        $data = $this->client->call($server, 'uapi_cpanel', [
            'cpanel.user' => self::user($userName),
            'cpanel.module' => 'StatsBar',
            'cpanel.function' => 'get_stats',
            'display' => 'emailaccounts|mysqldatabases',
        ]);
        $uapi = is_array($data['uapi'] ?? null) ? $data['uapi'] : throw WhmValue::bad();
        if (!WhmValue::flag($uapi, 'status')) {
            throw new HostingServerUnreadable(HostingServerUnreadable::REFUSED);
        }
        $counts = [];
        foreach (WhmValue::rows($uapi, 'data') as $row) {
            if (($row['id'] ?? null) === 'emailaccounts' || ($row['id'] ?? null) === 'mysqldatabases') {
                $counts[$row['id']] = WhmValue::number($row, '_count');
            }
        }

        return ['emailaccounts' => $counts['emailaccounts'] ?? throw WhmValue::bad(), 'mysqldatabases' => $counts['mysqldatabases'] ?? throw WhmValue::bad()];
    }

    private static function user(string $userName): string
    {
        return preg_match(self::USER, $userName) === 1 ? $userName : throw new \InvalidArgumentException('Not a hosting user name of ours.');
    }

    private static function package(string $package): string
    {
        return ServerReading::isPackage($package) ? $package : throw new \InvalidArgumentException('Not a package name we accept.');
    }

    /**
     * @template T
     * @param \Closure(): T $make
     * @return T
     */
    private static function accepted(\Closure $make): mixed
    {
        try {
            return $make();
        } catch (\InvalidArgumentException) {
            throw WhmValue::bad();
        }
    }
}
