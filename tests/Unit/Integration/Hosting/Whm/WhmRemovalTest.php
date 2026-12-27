<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Hosting\Whm;

use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Integration\Hosting\Whm\WhmClient;
use PaxofiCloud\Integration\Hosting\Whm\WhmHostingRemovals;
use PaxofiCloud\Integration\Hosting\Whm\WhmRemovalClient;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PHPUnit\Framework\TestCase;

/** Deleting an account on a cPanel server, against made-up answers in the documented form (THREAT-MODEL-HOSTING.md HO-86 to HO-89; H-38, H-39). */
final class WhmRemovalTest extends TestCase
{
    private const string USER = 'ab12cd34';

    private FakeProviderTransport $transport;
    private WhmRemovalClient $client;
    private WhmHostingRemovals $removals;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->client = new WhmRemovalClient(
            fn (ProviderEndpoint $endpoint, int $seconds): FakeProviderTransport => $this->transport,
            static fn (): ProviderCredential => new ProviderCredential('whmdel-test', (string) json_encode(['username' => 'paxofi', 'token' => str_repeat('b', 32), 'expires_on' => '2027-06-30'])),
            'example.com',
        );
        $this->removals = new WhmHostingRemovals($this->client);
    }

    /** HO-88: the everyday client cannot delete, and this one can do nothing else. */
    public function testOnlyThisClientDeletesAndItDoesNothingElse(): void
    {
        $everyday = new WhmClient(fn (): FakeProviderTransport => $this->transport, static fn (): null => null, 'example.com');
        $refused = [];
        foreach (['removeacct', 'killacct', 'backup_set_list_combined'] as $call) {
            try {
                $everyday->call($this->server(), $call);
            } catch (\LogicException) {
                $refused[] = $call;
            }
        }
        foreach (['createacct', 'suspendacct', 'unsuspendacct', 'create_user_session', 'uapi_cpanel', 'restoreaccount'] as $call) {
            try {
                $this->client->call($this->server(), $call);
            } catch (\LogicException) {
                $refused[] = $call;
            }
        }
        self::assertCount(9, $refused);
        self::assertSame([], $this->transport->sent);
        self::assertFalse($this->removals->simulated());
    }

    public function testItDeletesOneNamedAccountOfOurs(): void
    {
        $this->answer('removeacct', [], ['api.version' => 1, 'username' => self::USER, 'keepdns' => 0]);
        $this->removals->remove($this->server(), self::USER);
        $this->transport->assertScriptConsumed();
        self::assertSame('paxofi:' . str_repeat('b', 32), $this->transport->sent[0]['secret']);
        foreach (['root', '.*', '', 'ab12cd34 '] as $name) {
            try {
                $this->removals->remove($this->server(), $name);
                self::fail($name . ' was sent');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertCount(1, $this->transport->sent);
    }

    /** HO-75, HO-89: only a clear, empty list means that it is gone. */
    public function testOnlyAnEmptyListMeansGone(): void
    {
        $this->answer('listaccts', ['acct' => []], ['api.version' => 1, 'searchtype' => 'user', 'searchmethod' => 'exact', 'search' => self::USER]);
        self::assertNull($this->removals->find($this->server(), self::USER));
        $this->answer('listaccts', []);
        self::assertSame(HostingServerUnreadable::BAD_ANSWER, $this->reason(fn () => $this->removals->find($this->server(), self::USER)));
        $this->answer('listaccts', ['acct' => [['user' => self::USER, 'domain' => 'Shop.example.ng', 'plan' => 'cloud_start', 'suspended' => 1, 'suspendreason' => 'Not renewed']]]);
        $found = $this->removals->find($this->server(), self::USER);
        self::assertSame(['shop.example.ng', 'Not renewed'], [$found?->domain, $found?->suspendReason]);
    }

    /** HO-87: only a backup on another machine counts, and the newest one. */
    public function testOnlyBackupsOnAnotherMachineCount(): void
    {
        $this->answer('backup_set_list_combined', [
            'backup_set' => [
                self::USER => [
                    ['when' => '2027-12-20T00:00:00.000Z', 'where' => 'Away1'],
                    ['when' => '2027-12-22T00:00:00.000Z', 'where' => 'Away1'],
                    ['when' => '2027-12-21T00:00:00.000Z', 'where' => 'Away1'],
                    ['when' => '2027-12-24T00:00:00.000Z', 'where' => 'local'],
                    ['when' => '2027-12-25T00:00:00.000Z', 'where' => 'Disk2'],
                    ['when' => '2027-12-26T00:00:00.000Z', 'where' => 'Unknown'],
                ],
                'zz99zz99' => [['when' => '2027-12-24T00:00:00.000Z', 'where' => 'local']],
            ],
            'destination_legend' => ['Away1' => ['name' => 'Storage box', 'type' => 'SFTP'], 'Disk2' => ['name' => 'More', 'type' => 'Local']],
        ]);
        self::assertSame([self::USER => '2027-12-22'], array_map(static fn (\DateTimeImmutable $d): string => $d->format('Y-m-d'), $this->removals->backups($this->server())));

        $this->answer('backup_set_list_combined', ['backup_set' => [], 'destination_legend' => []]);
        self::assertSame([], $this->removals->backups($this->server()));
        foreach ([[], ['backup_set' => [self::USER => 'x']], ['backup_set' => [self::USER => [['when' => '2027-13-01', 'where' => 'local']]]], ['backup_set' => [self::USER => [['when' => 'today', 'where' => 'local']]]]] as $bad) {
            $this->answer('backup_set_list_combined', $bad);
            self::assertSame(HostingServerUnreadable::BAD_ANSWER, $this->reason(fn () => $this->removals->backups($this->server())));
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, int|string>|null $query
     */
    private function answer(string $function, array $data, ?array $query = null): void
    {
        $this->transport->expect('GET', '/json-api/' . $function, 200, ['metadata' => ['command' => $function, 'result' => 1, 'reason' => 'OK', 'version' => 1], 'data' => $data], $query);
    }

    /** @param \Closure(): mixed $call */
    private function reason(\Closure $call): string
    {
        try {
            $call();
        } catch (HostingServerUnreadable $e) {
            return $e->reason;
        }
        self::fail('No fault was raised.');
    }

    private function server(): HostingServer
    {
        return new HostingServer(str_repeat('a', 32), 'Web 1', 'web1.example.com', ServerState::Open, 200, 80);
    }
}
