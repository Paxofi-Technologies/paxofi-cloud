<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Hosting\Whm;

use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Hosting\NewHostingAccount;
use PaxofiCloud\Domain\Hosting\HostingApp;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Application\Reconciliation\ListedHostingAccount;
use PaxofiCloud\Integration\Hosting\Whm\WhmAccountLister;
use PaxofiCloud\Integration\Hosting\Whm\WhmCaller;
use PaxofiCloud\Integration\Hosting\Whm\WhmClient;
use PaxofiCloud\Integration\Hosting\Whm\WhmHostingAccounts;
use PaxofiCloud\Integration\Hosting\Whm\WhmServerReader;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The real WHM calls against made-up answers in the documented form (THREAT-MODEL-HOSTING.md HO-4, HO-5, HO-13 to HO-20, HO-75, HO-76; H-02, H-35, H-36). */
final class WhmHostingTest extends TestCase
{
    private const string USER = 'ab12cd34';

    private FakeProviderTransport $transport;
    private WhmHostingAccounts $accounts;
    private WhmServerReader $reader;
    private WhmAccountLister $lister;
    /** @var list<array{string, int}> */
    private array $opened = [];
    private int $credentialReads = 0;
    private ?string $stored;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->stored = (string) json_encode(['username' => 'paxofi', 'token' => str_repeat('a', 32), 'expires_on' => '2027-06-30']);
        $client = new WhmClient(
            function (ProviderEndpoint $endpoint, int $seconds): FakeProviderTransport {
                $this->opened[] = [$endpoint->authorization('x'), $seconds];

                return $this->transport;
            },
            function (): ?ProviderCredential {
                ++$this->credentialReads;

                return $this->stored === null ? null : new ProviderCredential('whm-test', $this->stored);
            },
            'example.com',
        );
        $this->accounts = new WhmHostingAccounts($client);
        $this->reader = new WhmServerReader($client);
        $this->lister = new WhmAccountLister($client);
    }

    public function testEveryCallGoesToThatServersWhmNameWithItsOwnToken(): void
    {
        $this->answer('listaccts', ['acct' => []], ['api.version' => 1, 'searchtype' => 'user', 'searchmethod' => 'exact', 'search' => self::USER]);

        self::assertNull($this->accounts->find($this->server(), self::USER));
        self::assertSame('https://web1.example.com', $this->transport->sent[0]['baseUrl']);
        self::assertSame('paxofi:' . str_repeat('a', 32), $this->transport->sent[0]['secret']);
        self::assertSame([['Authorization: whm x', WhmClient::READ_SECONDS]], $this->opened);
        self::assertFalse($this->accounts->simulated());
    }

    public function testWhmIsCalledOnItsOwnPortWithTheServersOwnName(): void
    {
        $endpoint = WhmCaller::endpoint('web1.example.com');

        self::assertSame('web1.example.com', $endpoint->host);
        self::assertSame(ProviderEndpoint::WHM_PORT, $endpoint->port);
        self::assertSame('https://web1.example.com:2087/json-api/listaccts?api.version=1', $endpoint->url('/json-api/listaccts', ['api.version' => 1]));
    }

    public function testATokenIsNeverOpenedForAServerThatIsNotOurs(): void
    {
        self::assertSame(HostingServerUnreadable::REFUSED, $this->reason(fn () => $this->accounts->find($this->server('web1.example.com.evil.test'), self::USER)));
        self::assertSame(0, $this->credentialReads);
        self::assertSame([], $this->transport->sent);
    }

    public function testWithoutAUsableTokenNothingIsSent(): void
    {
        $this->stored = null;
        self::assertSame(HostingServerUnreadable::NO_TOKEN, $this->reason(fn () => $this->accounts->find($this->server(), self::USER)));
        foreach (['{"username":"root","token":"' . str_repeat('a', 32) . '"}', '{"username":"paxofi","token":"a:b"}', 'plain'] as $bad) {
            $this->stored = $bad;
            self::assertSame(HostingServerUnreadable::REFUSED, $this->reason(fn () => $this->accounts->find($this->server(), self::USER)), $bad);
        }
        self::assertSame([], $this->transport->sent);
    }

    public function testAnAccountIsFoundWithItsStop(): void
    {
        $this->answer('listaccts', ['acct' => [self::account()]]);
        $this->answer('listaccts', ['acct' => [['suspended' => 1, 'suspendreason' => 'paxofi:unpaid'] + self::account()]]);

        $running = $this->accounts->find($this->server(), self::USER);
        $stopped = $this->accounts->find($this->server(), self::USER);
        self::assertNotNull($running);
        self::assertNotNull($stopped);
        self::assertSame(['shop.example.ng', 'cloud_start', null], [$running->domain, $running->package, $running->suspendReason]);
        self::assertSame('paxofi:unpaid', $stopped->suspendReason);
    }

    /** THREAT-MODEL-RECONCILIATION.md RC-7. */
    public function testTheWholeListForTheNightlyComparison(): void
    {
        $this->answer('listaccts', ['acct' => [['user' => 'ab12cd34', 'domain' => 'Shop.example.ng', 'suspended' => 1, 'email' => 'SECRET'], ['user' => 'other', 'domain' => 'other.com', 'suspended' => 0]]], ['api.version' => 1, 'want' => 'user,domain,suspended']);
        $accounts = $this->lister->accounts($this->server());
        self::assertEquals([new ListedHostingAccount('ab12cd34', 'shop.example.ng', true), new ListedHostingAccount('other', 'other.com', false)], $accounts);

        $this->answer('listaccts', ['acct' => [['user' => 'ab12cd34', 'domain' => 'shop.example.ng']]]);
        self::assertSame(HostingServerUnreadable::BAD_ANSWER, $this->reason(fn () => $this->lister->accounts($this->server())));
    }

    /** HO-75: only a clear, empty list means "no such account"; a refusal never does. */
    public function testARefusalIsNeverReadAsNoSuchAccount(): void
    {
        $this->refuse('listaccts');
        self::assertSame(HostingServerUnreadable::REFUSED, $this->reason(fn () => $this->accounts->find($this->server(), self::USER)));
        $this->answer('listaccts', ['acct' => [['user' => 'other123'] + self::account()]]);
        self::assertSame(HostingServerUnreadable::BAD_ANSWER, $this->reason(fn () => $this->accounts->find($this->server(), self::USER)));
    }

    public function testCreatingSendsNoPasswordAndAsksForNothingExtra(): void
    {
        $this->answer('createacct', [], ['api.version' => 1, 'username' => self::USER, 'domain' => 'shop.example.ng', 'plan' => 'cloud_start', 'contactemail' => 'ada@example.test', 'showpass' => 'n', 'forcedns' => 0, 'reseller' => 0, 'hasshell' => 0]);

        $this->accounts->create($this->server(), new NewHostingAccount(self::USER, 'shop.example.ng', 'cloud_start', 'ada@example.test'));
        $this->transport->assertScriptConsumed();
        self::assertSame(WhmClient::WRITE_SECONDS, $this->opened[0][1]);
    }

    public function testTheOtherChangesNameTheAccountAndNothingElse(): void
    {
        $this->answer('changepackage', [], ['api.version' => 1, 'user' => self::USER, 'pkg' => 'cloud_grow']);
        $this->answer('suspendacct', [], ['api.version' => 1, 'user' => self::USER, 'reason' => 'paxofi:unpaid', 'disallowun' => 0]);
        $this->answer('unsuspendacct', [], ['api.version' => 1, 'user' => self::USER]);
        $this->answer('start_autossl_check_for_one_user', ['pid' => 5], ['api.version' => 1, 'username' => self::USER]);

        $this->accounts->changePackage($this->server(), self::USER, 'cloud_grow');
        $this->accounts->suspend($this->server(), self::USER, 'paxofi:unpaid');
        $this->accounts->unsuspend($this->server(), self::USER);
        $this->accounts->startCertificateCheck($this->server(), self::USER);
        $this->transport->assertScriptConsumed();
    }

    public function testAUserNameThatIsNotOursIsNeverSent(): void
    {
        foreach (['root', '.*', 'ab12cd3', 'ab12cd34&x=1'] as $name) {
            try {
                $this->accounts->suspend($this->server(), $name, 'x');
                self::fail($name . ' was sent');
            } catch (\InvalidArgumentException) {
                self::assertSame([], $this->transport->sent);
            }
        }
    }

    public function testATakenUserNameIsNotFree(): void
    {
        $this->answer('verify_new_username', [], ['api.version' => 1, 'user' => self::USER]);
        $this->refuse('verify_new_username');
        $this->transport->expectFailure('GET', '/json-api/verify_new_username');

        self::assertSame([true, false], [$this->accounts->userNameIsFree($this->server(), self::USER), $this->accounts->userNameIsFree($this->server(), self::USER)]);
        self::assertSame(HostingServerUnreadable::UNREACHABLE, $this->reason(fn () => $this->accounts->userNameIsFree($this->server(), self::USER)));
    }

    public function testUsageIsPutTogetherFromFourAnswers(): void
    {
        $this->answer('listaccts', ['acct' => [self::account()]]);
        $this->answer('showbw', ['acct' => [['user' => self::USER, 'totalbytes' => 1_048_577, 'limit' => 53_687_091_200]]], ['api.version' => 1, 'searchtype' => 'user', 'search' => '^' . self::USER . '$']);
        $this->answer('uapi_cpanel', self::stats('3', '1'), ['api.version' => 1, 'cpanel.user' => self::USER, 'cpanel.module' => 'StatsBar', 'cpanel.function' => 'get_stats', 'display' => 'emailaccounts|mysqldatabases']);

        $this->answer('uapi_cpanel', self::domains(['two.example.ng', 'three.example.ng']), ['api.version' => 1, 'cpanel.user' => self::USER, 'cpanel.module' => 'DomainInfo', 'cpanel.function' => 'list_domains', 'hide_temporary_domains' => 0]);

        $usage = $this->accounts->usage($this->server(), self::USER);
        self::assertSame(2, $usage->extraDomains);
        self::assertSame([14, 10240, 2, 51200, 3, 1, '8.8.8.8'], [$usage->diskMb, $usage->diskLimitMb, $usage->bandwidthMb, $usage->bandwidthLimitMb, $usage->mailboxes, $usage->databases, $usage->address]);
    }

    public function testUnlimitedAndNoTrafficYetAreUnderstood(): void
    {
        $this->answer('listaccts', ['acct' => [['disklimit' => 'unlimited', 'diskused' => '0M'] + self::account()]]);
        $this->answer('showbw', ['acct' => []]);
        $this->answer('uapi_cpanel', self::stats('0', '0'));
        $this->answer('uapi_cpanel', self::domains([]));

        $usage = $this->accounts->usage($this->server(), self::USER);
        self::assertSame([0, null, 0, null], [$usage->diskMb, $usage->diskLimitMb, $usage->bandwidthMb, $usage->bandwidthLimitMb]);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badAccounts(): iterable
    {
        yield 'disk not a number' => [['diskused' => 'lots']];
        yield 'negative disk' => [['diskused' => '-1M']];
        yield 'limit missing' => [['disklimit' => null]];
        yield 'private address' => [['ip' => '10.0.0.4']];
        yield 'not an address' => [['ip' => 'x']];
    }

    /** @param array<string, mixed> $bad */
    #[DataProvider('badAccounts')]
    public function testUsageOutsideTheDocumentedFormIsRefused(array $bad): void
    {
        $this->answer('listaccts', ['acct' => [$bad + self::account()]]);
        $this->answer('showbw', ['acct' => []]);
        $this->answer('uapi_cpanel', self::stats('0', '0'));
        $this->answer('uapi_cpanel', self::domains([]));
        self::assertSame(HostingServerUnreadable::BAD_ANSWER, $this->reason(fn () => $this->accounts->usage($this->server(), self::USER)));
    }

    /** HO-80: cPanel can answer this call with blanks and no error, which must not count as "no extra websites". */
    public function testBlankDomainsAreNotReadAsNone(): void
    {
        foreach ([['addon_domains' => [], 'main_domain' => null], ['addon_domains' => [], 'main_domain' => 'other.example.ng'], ['main_domain' => 'shop.example.ng']] as $blank) {
            $this->answer('listaccts', ['acct' => [self::account()]]);
            $this->answer('showbw', ['acct' => []]);
            $this->answer('uapi_cpanel', self::stats('0', '0'));
            $this->answer('uapi_cpanel', ['uapi' => ['status' => 1, 'data' => $blank]]);
            self::assertSame(HostingServerUnreadable::BAD_ANSWER, $this->reason(fn () => $this->accounts->usage($this->server(), self::USER)));
        }
    }

    private const string KEY = 'v=DKIM1; k=rsa; p=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA;';

    /**
     * @param array<string, mixed> $spf
     * @param array<string, mixed> $dkim
     */
    private function mailAnswers(array $spf = [], array $dkim = []): void
    {
        $rows = [['domain' => 'shop.example.ng', 'ip_version' => 6, 'expected' => 'ip6:2001:db8:0:0:0:0:0:1'], $spf + ['domain' => 'shop.example.ng', 'ip_version' => 4, 'expected' => 'ip4:8.8.4.4', 'state' => 'MISSING']];
        $this->answer('uapi_cpanel', ['uapi' => ['status' => 1, 'data' => $rows]], ['api.version' => 1, 'cpanel.user' => self::USER, 'cpanel.module' => 'EmailAuth', 'cpanel.function' => 'validate_current_spfs', 'domain' => 'shop.example.ng']);
        $this->answer('uapi_cpanel', ['uapi' => ['status' => 1, 'data' => [$dkim + ['domain' => 'default._domainkey.shop.example.ng', 'state' => 'MISSING', 'expected' => self::KEY]]]], ['api.version' => 1, 'cpanel.user' => self::USER, 'cpanel.module' => 'EmailAuth', 'cpanel.function' => 'validate_current_dkims', 'domain' => 'shop.example.ng']);
    }

    /** HO-79. */
    public function testTheEmailRecordsComeFromTheServer(): void
    {
        $this->mailAnswers();
        $this->mailAnswers(dkim: ['state' => 'NOPUB', 'expected' => '']);
        $mail = $this->accounts->mail($this->server(), self::USER, 'shop.example.ng');
        self::assertSame(['8.8.4.4', self::KEY], [$mail->sender, $mail->key]);
        self::assertNull($this->accounts->mail($this->server(), self::USER, 'shop.example.ng')->key);
        $this->transport->assertScriptConsumed();
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function badMail(): iterable
    {
        yield 'another domain sends' => [['domain' => 'other.example.ng'], []];
        yield 'more than an address' => [['expected' => 'ip4:8.8.4.4 include:evil.test'], []];
        yield 'a private address' => [['expected' => 'ip4:10.0.0.5'], []];
        yield 'another domain signs' => [[], ['domain' => 'default._domainkey.other.example.ng']];
        yield 'not a key' => [[], ['expected' => 'v=spf1 +all']];
        yield 'no key and no reason' => [[], ['expected' => null]];
    }

    /**
     * H-37.
     *
     * @param array<string, mixed> $spf
     * @param array<string, mixed> $dkim
     */
    #[DataProvider('badMail')]
    public function testEmailRecordsOutsideTheDocumentedFormAreRefused(array $spf, array $dkim): void
    {
        $this->mailAnswers($spf, $dkim);
        self::assertSame(HostingServerUnreadable::BAD_ANSWER, $this->reason(fn () => $this->accounts->mail($this->server(), self::USER, 'shop.example.ng')));
    }

    /** H-37: the same cPanel module hands out private keys. */
    public function testOnlyTheListedCpanelCallsAreSent(): void
    {
        $client = new WhmClient(fn (): FakeProviderTransport => $this->transport, static fn (): ?ProviderCredential => null, 'example.com');
        foreach (['EmailAuth' => 'fetch_dkim_private_keys', 'Email' => 'add_pop', '' => ''] as $module => $function) {
            try {
                $client->call($this->server(), 'uapi_cpanel', ['cpanel.user' => self::USER, 'cpanel.module' => $module, 'cpanel.function' => $function]);
                self::fail($function . ' was let through');
            } catch (\LogicException) {
                self::assertSame([], $this->transport->sent);
            }
        }
    }

    public function testPackageLimitsComeFromTheServer(): void
    {
        $packages = ['pkg' => [
            ['name' => 'other', 'QUOTA' => 'unlimited'],
            ['name' => 'cloud_start', 'QUOTA' => '10240', 'BWLIMIT' => 51200, 'MAXPOP' => '10', 'MAXSQL' => 'unlimited', 'MAXADDON' => '0'],
        ]];
        $this->answer('listpkgs', $packages, ['api.version' => 1, 'want' => 'creatable']);
        $this->answer('listpkgs', $packages);

        $limits = $this->accounts->packageLimits($this->server(), 'cloud_start');
        self::assertSame([10240, 51200, 10, null, 0], [$limits->diskMb, $limits->bandwidthMb, $limits->mailboxes, $limits->databases, $limits->extraDomains]);
        self::assertSame(HostingServerUnreadable::REFUSED, $this->reason(fn () => $this->accounts->packageLimits($this->server(), 'missing')));
    }

    public function testALinkIsAskedForThisUserOnly(): void
    {
        $link = 'https://web1.example.com:2083/cpsess1234567890/login/?session=x';
        $this->answer('create_user_session', ['url' => $link], ['api.version' => 1, 'user' => self::USER, 'service' => 'cpaneld', 'preferred_domain' => 'web1.example.com', 'app' => 'Email_Accounts']);
        $this->answer('create_user_session', ['url' => $link], ['api.version' => 1, 'user' => self::USER, 'service' => 'cpaneld', 'preferred_domain' => 'web1.example.com']);
        $this->answer('create_user_session', []);

        self::assertSame($link, $this->accounts->openLink($this->server(), self::USER, HostingApp::Email));
        self::assertSame($link, $this->accounts->openLink($this->server(), self::USER, HostingApp::Cpanel));
        self::assertSame(HostingServerUnreadable::BAD_ANSWER, $this->reason(fn () => $this->accounts->openLink($this->server(), self::USER, HostingApp::Cpanel)));
    }

    public function testAReadingAddsUpTheAccountsDiskUseAndSkipsNamesWeNeverSell(): void
    {
        // 40,000 MiB + 1,000 MiB on 100 GB: 42.99 GB, so 43 % (rounded up). No root-only call is made.
        $this->answer('listaccts', ['acct' => [['user' => 'a', 'diskused' => '40000M'], ['user' => 'b', 'diskused' => '1000M']]], ['api.version' => 1, 'want' => 'user,diskused']);
        $this->answer('listpkgs', ['pkg' => [['name' => 'cloud_start'], ['name' => '<b>'], ['name' => 'cloud_grow']]]);

        $reading = $this->reader->read($this->server(disk: 100));
        self::assertSame([2, 43, ['cloud_grow', 'cloud_start']], [$reading->accounts, $reading->diskPercent, $reading->packages]);
        self::assertCount(2, $this->transport->sent);
    }

    public function testAServerOverItsSpaceReadsAsFullAndAnEmptyOneAsNone(): void
    {
        $this->answer('listaccts', ['acct' => [['user' => 'a', 'diskused' => '200000M']]]);
        $this->answer('listpkgs', ['pkg' => []]);
        self::assertSame(100, $this->reader->read($this->server(disk: 100))->diskPercent);

        $this->answer('listaccts', ['acct' => []]);
        $this->answer('listpkgs', ['pkg' => []]);
        self::assertSame(0, $this->reader->read($this->server(disk: 100))->diskPercent);
    }

    public function testWithoutItsDiskSpaceAServerIsNotCalled(): void
    {
        self::assertSame(HostingServerUnreadable::NO_DISK_SIZE, $this->reason(fn () => $this->reader->read($this->server(disk: null))));
        self::assertSame([], $this->transport->sent);
        self::assertSame(0, $this->credentialReads);
    }

    public function testADiskUseWeCannotReadIsABadAnswer(): void
    {
        $this->answer('listaccts', ['acct' => [['user' => 'a', 'diskused' => 'lots']]]);
        self::assertSame(HostingServerUnreadable::BAD_ANSWER, $this->reason(fn () => $this->reader->read($this->server(disk: 100))));
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function badReplies(): iterable
    {
        $ok = '{"metadata":{"command":"listaccts","result":1},"data":{"acct":[]}}';
        yield 'token refused' => [403, '', HostingServerUnreadable::REFUSED];
        yield 'token unknown' => [401, $ok, HostingServerUnreadable::REFUSED];
        yield 'server fault' => [500, $ok, HostingServerUnreadable::UNREACHABLE];
        yield 'too many calls' => [429, '', HostingServerUnreadable::UNREACHABLE];
        yield 'redirect' => [302, $ok, HostingServerUnreadable::BAD_ANSWER];
        yield 'sign-in page' => [200, '<html>', HostingServerUnreadable::BAD_ANSWER];
        yield 'answer to another call' => [200, str_replace('listaccts', 'version', $ok), HostingServerUnreadable::BAD_ANSWER];
        yield 'no result' => [200, str_replace(',"result":1', '', $ok), HostingServerUnreadable::BAD_ANSWER];
        yield 'list missing' => [200, str_replace('"acct"', '"x"', $ok), HostingServerUnreadable::BAD_ANSWER];
    }

    #[DataProvider('badReplies')]
    public function testEveryFaultGetsAFixedReason(int $status, string $body, string $reason): void
    {
        $this->transport->expectRaw('GET', '/json-api/listaccts', $status, $body);
        self::assertSame($reason, $this->reason(fn () => $this->accounts->find($this->server(), self::USER)));
    }

    /** H-02, HO-15: neither the token nor the server's own words are in an error. */
    public function testErrorsCarryNeitherTheTokenNorTheServersWords(): void
    {
        $this->refuse('createacct');
        try {
            $this->accounts->create($this->server(), new NewHostingAccount(self::USER, 'shop.example.ng', 'cloud_start', 'ada@example.test'));
            self::fail('not refused');
        } catch (HostingServerUnreadable $e) {
            self::assertStringNotContainsString('secret words', (string) $e);
            self::assertStringNotContainsString(str_repeat('a', 32), (string) $e);
        }
    }

    /** HO-5, HO-20, HO-55: there is no way here to delete an account or read a private key. */
    public function testCallsOutsideTheListCannotBeMade(): void
    {
        $client = new WhmClient(fn (): FakeProviderTransport => $this->transport, static fn (): ?ProviderCredential => null, 'example.com');
        foreach (['removeacct', 'fetch_vhost_ssl_components', 'passwd', 'api_token_create'] as $function) {
            try {
                $client->call($this->server(), $function);
                self::fail($function . ' was allowed');
            } catch (\LogicException) {
                self::assertSame([], $this->transport->sent);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string|int>|null $query
     */
    private function answer(string $function, array $data, ?array $query = null): void
    {
        $this->transport->expect('GET', '/json-api/' . $function, 200, ['metadata' => ['command' => $function, 'result' => 1, 'reason' => 'OK', 'version' => 1], 'data' => $data], $query);
    }

    private function refuse(string $function): void
    {
        $this->transport->expect('GET', '/json-api/' . $function, 200, ['metadata' => ['command' => $function, 'result' => 0, 'reason' => 'secret words', 'output' => ['raw' => 'secret words'], 'version' => 1]]);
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

    private function server(string $host = 'web1.example.com', ?int $disk = 140): HostingServer
    {
        return new HostingServer(str_repeat('a', 32), 'Web 1', $host, ServerState::Open, 200, 80, diskGb: $disk);
    }

    /** @return array<string, mixed> */
    private static function account(): array
    {
        return ['user' => self::USER, 'domain' => 'shop.example.ng', 'plan' => 'cloud_start', 'suspended' => 0, 'suspendreason' => 'not suspended', 'disklimit' => '10240M', 'diskused' => '14M', 'ip' => '8.8.8.8'];
    }

    /**
     * @param list<string> $extra
     * @return array<string, mixed>
     */
    private static function domains(array $extra): array
    {
        return ['uapi' => ['status' => 1, 'data' => ['main_domain' => 'shop.example.ng', 'addon_domains' => $extra, 'parked_domains' => [], 'sub_domains' => []]]];
    }

    /** @return array<string, mixed> */
    private static function stats(string $mailboxes, string $databases): array
    {
        return ['uapi' => ['status' => 1, 'data' => [['id' => 'emailaccounts', '_count' => $mailboxes, '_max' => '10'], ['id' => 'mysqldatabases', '_count' => $databases, '_max' => '2']]]];
    }
}
