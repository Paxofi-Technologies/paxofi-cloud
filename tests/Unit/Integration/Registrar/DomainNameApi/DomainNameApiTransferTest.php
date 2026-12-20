<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Domains\TransferOut\TransferCodeRead;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutStatus;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInRequest;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInStatus;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiEnvironment;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiRegistrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-293 to PV-299; PV-T142 to PV-T144. */
final class DomainNameApiTransferTest extends TestCase
{
    private const string CODE = 'Xy7#kP2-qL9!';
    private const string DOMAIN = 'example.com';

    private FakeProviderTransport $transport;
    private RecordingLogger $logger;
    private InMemoryAuditLog $auditLog;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
        $this->logger = new RecordingLogger();
        $this->auditLog = new InMemoryAuditLog();
    }

    private function registrar(bool $writes = true, bool $credential = true): DomainNameApiRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail($this->auditLog, new FixedClock(new \DateTimeImmutable('2026-12-20T09:00:00Z')), $this->logger));
        $credentials = new StaticCredentialSource($credential ? ['domainnameapi-production' => '{"reseller_id":"abc","api_key":"abcdefgh12"}'] : []);

        return new DomainNameApiRegistrar(new DomainNameApiClient($this->transport, $credentials, 'domainnameapi-production', DomainNameApiEnvironment::Live, $guard));
    }

    private static function request(): TransferInRequest
    {
        return new TransferInRequest(self::DOMAIN, self::CODE, 1, WhoisPrivacy::Private, DomainNameApiRegistrarTest::request()->registrant);
    }

    public function testATransferSendsTheCodePeriodAndContactsAndWaits(): void
    {
        $this->transport->expect('POST', '/domains/transfer', 200, ['id' => 5, 'domainName' => self::DOMAIN, 'status' => 'WaitingForIncomingTransfer']);

        $outcome = $this->registrar()->transfer(self::request());

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        $body = $this->transport->sent[0]['request']->json;
        self::assertIsArray($body);
        self::assertSame([self::DOMAIN, self::CODE, 1], [$body['domainName'], $body['authCode'], $body['period']]);
        self::assertIsArray($body['contacts']);
        self::assertSame(['Registrant', 'Admin', 'Tech', 'Billing'], array_column($body['contacts'], 'contactType'));
        self::assertArrayNotHasKey('nameServers', $body, 'PV-264: the domain keeps its own name servers');
        self::assertStringNotContainsString(self::CODE, (string) json_encode([$outcome, $this->logger->records, $this->auditLog->events]), 'PV-261');
    }

    /** @return iterable<string, array{int, string, string, string, bool}> */
    public static function transferReplies(): iterable
    {
        yield 'refused in a 200' => [200, '{"success":false}', JobOutcome::FAILED, 'registrar_refused', false];
        yield 'validation' => [400, '{"error":{"code":"Dna.DomainService:Domain:99"}}', JobOutcome::FAILED, 'registrar_refused', false];
        yield 'not found' => [404, '', JobOutcome::FAILED, 'registrar_refused', false];
        yield 'conflict' => [409, '', JobOutcome::FAILED, 'registrar_refused', false];
        yield 'wrong code (seen on OTE)' => [403, '{"error":{"code":"Dna.DomainService:Domain:10047"}}', JobOutcome::FAILED, 'registrar_refused', false];
        yield 'no such domain (seen on OTE)' => [403, '{"error":{"code":"Dna.DomainService:Epp:10001"}}', JobOutcome::FAILED, 'registrar_refused', false];
        yield 'forbidden without a registrar code' => [403, '{"error":"Forbidden"}', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'balance low' => [400, '{"error":{"code":"Dna.DepositService:Deposit:10002"}}', JobOutcome::NEEDS_STAFF, 'registrar_balance_low', false];
        yield 'unauthorised' => [401, '', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised', false];
        yield 'rate limited' => [429, '', JobOutcome::RETRY, 'rate_limited', false];
        yield 'server error' => [502, '', JobOutcome::RETRY, 'registrar_error', true];
        yield 'unreadable 200' => [200, '<html>ok</html>', JobOutcome::RETRY, 'reply_unreadable', true];
    }

    #[DataProvider('transferReplies')]
    public function testTransferRepliesAreClassified(int $status, string $body, string $result, string $code, bool $uncertain): void
    {
        $this->transport->expectRaw('POST', '/domains/transfer', $status, $body);

        $outcome = $this->registrar()->transfer(self::request());

        self::assertSame([$result, $code, $uncertain], [$outcome->result, $outcome->code, $outcome->uncertain]);
    }

    public function testATransferTimeoutIsUncertainAndWritesOffOrNoCredentialNeedStaff(): void
    {
        $this->transport->expectFailure('POST', '/domains/transfer');
        $timeout = $this->registrar()->transfer(self::request());
        self::assertSame([JobOutcome::RETRY, 'transport', true], [$timeout->result, $timeout->code, $timeout->uncertain]);

        self::assertSame('writes_disabled', $this->registrar(writes: false)->transfer(self::request())->code);
        self::assertSame('credential_missing', $this->registrar(credential: false)->transfer(self::request())->code);
        self::assertSame('writes_disabled', $this->registrar(writes: false)->setLock(self::DOMAIN, false)->code);
        self::assertCount(1, $this->transport->sent, 'DR-4: nothing is sent with writes off');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function transferInStates(): iterable
    {
        yield 'active' => [['domainName' => self::DOMAIN, 'status' => 'Active', 'expirationDate' => '2027-12-20T10:00:00'], TransferInStatus::COMPLETED];
        yield 'active by code' => [['domainName' => self::DOMAIN, 'status' => 0, 'expirationDate' => '2027-12-20T10:00:00'], TransferInStatus::COMPLETED];
        yield 'waiting' => [['domainName' => self::DOMAIN, 'status' => 'WaitingForIncomingTransfer'], TransferInStatus::PENDING];
        yield 'waiting by code' => [['domainName' => self::DOMAIN, 'status' => 3], TransferInStatus::PENDING];
        yield 'confirmation email' => [['domainName' => self::DOMAIN, 'status' => 'ConfirmationEmailSend'], TransferInStatus::PENDING];
        yield 'unknown status' => [['domainName' => self::DOMAIN, 'status' => 'PendingDelete'], TransferInStatus::PROBLEM];
        yield 'no status' => [['domainName' => self::DOMAIN], TransferInStatus::PROBLEM];
        yield 'another domain' => [['domainName' => 'other.com', 'status' => 'Active', 'expirationDate' => '2027-12-20T10:00:00'], TransferInStatus::PROBLEM];
    }

    /** @param array<string, mixed> $info */
    #[DataProvider('transferInStates')]
    public function testTransferInStatusOnlyCompletesOnActive(array $info, string $state): void
    {
        $this->transport->expect('GET', '/domains/info', 200, $info, ['DomainName' => self::DOMAIN]);

        $status = $this->registrar()->transferStatus(self::DOMAIN);

        self::assertSame($state, $status->state, 'PV-T142');
        if ($state === TransferInStatus::COMPLETED) {
            self::assertSame('2027-12-20T07:00:00+00:00', $status->expiresAt?->format(DATE_ATOM), 'PV-153: Turkey time');
        }
        self::assertSame('GET', $this->transport->sent[0]['request']->method, 'PV-295: a read, never a second transfer');
    }

    public function testTransferInStatusNotFoundAndProblems(): void
    {
        $this->transport
            ->expectRaw('GET', '/domains/info', 404, '')
            ->expectRaw('GET', '/domains/info', 400, '{"error":{"code":"Dna.DomainService:Domain:10007"}}')
            ->expectRaw('GET', '/domains/info', 403, '')
            ->expectRaw('GET', '/domains/info', 503, '')
            ->expectFailure('GET', '/domains/info');
        $r = $this->registrar();

        $seen = array_map(static function () use ($r): array {
            $status = $r->transferStatus(self::DOMAIN);

            return [$status->state, $status->problem === null ? null : $status->problem->result, $status->problem === null ? null : $status->problem->code];
        }, range(1, 5));

        self::assertSame([
            [TransferInStatus::NOT_FOUND, null, null],
            [TransferInStatus::NOT_FOUND, null, null],
            [TransferInStatus::PROBLEM, JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'],
            [TransferInStatus::PROBLEM, JobOutcome::RETRY, 'registrar_error'],
            [TransferInStatus::PROBLEM, JobOutcome::RETRY, 'transport'],
        ], $seen);
    }

    public function testLockAndUnlockUseTheirOwnPathsAndSendOnlyTheName(): void
    {
        $this->transport->expect('POST', '/domains/lock', 200, ['success' => true])->expect('POST', '/domains/unlock', 200, []);

        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar()->setLock(self::DOMAIN, true)->result);
        self::assertSame(JobOutcome::SUCCEEDED, $this->registrar()->setLock(self::DOMAIN, false)->result);
        self::assertSame(['domainName' => self::DOMAIN], $this->transport->sent[0]['request']->json);
        self::assertSame(['domainName' => self::DOMAIN], $this->transport->sent[1]['request']->json);
    }

    /** @return iterable<string, array{int, string, string, string}> */
    public static function lockReplies(): iterable
    {
        yield 'refused in a 200' => [200, '{"success":false}', JobOutcome::NEEDS_STAFF, 'lock_refused'];
        yield 'refused' => [422, '', JobOutcome::NEEDS_STAFF, 'lock_refused'];
        yield 'unauthorised' => [403, '', JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'];
        yield 'refused with a registrar code' => [403, '{"error":{"code":"Dna.DomainService:Domain:10001"}}', JobOutcome::NEEDS_STAFF, 'lock_refused'];
        yield 'empty 204 (seen on OTE)' => [204, '', JobOutcome::SUCCEEDED, ''];
        yield 'rate limited' => [429, '', JobOutcome::RETRY, 'rate_limited'];
        yield 'server error' => [500, '', JobOutcome::RETRY, 'registrar_error'];
    }

    #[DataProvider('lockReplies')]
    public function testLockRepliesAreClassified(int $status, string $body, string $result, string $code): void
    {
        $this->transport->expectRaw('POST', '/domains/unlock', $status, $body);

        $outcome = $this->registrar()->setLock(self::DOMAIN, false);

        self::assertSame([$result, $code], [$outcome->result, $outcome->code ?? '']);
    }

    public function testTheCodeIsReadOnlyFromThisDomainsRecordAndNeverLogged(): void
    {
        $this->transport
            ->expect('GET', '/domains/info', 200, ['domainName' => self::DOMAIN, 'authCode' => self::CODE], ['DomainName' => self::DOMAIN])
            ->expect('GET', '/domains/info', 200, ['domainName' => self::DOMAIN, 'eppCode' => self::CODE])
            ->expect('GET', '/domains/info', 200, ['domainName' => 'other.com', 'authCode' => self::CODE])
            ->expect('GET', '/domains/info', 200, ['domainName' => self::DOMAIN, 'authCode' => 'ab'])
            ->expect('GET', '/domains/info', 200, ['domainName' => self::DOMAIN])
            ->expectRaw('GET', '/domains/info', 404, '');
        $r = $this->registrar();

        $reads = array_map(static fn (): TransferCodeRead => $r->authCode(self::DOMAIN), range(1, 6));
        $read = $reads[0];
        $seen = array_map(static fn (TransferCodeRead $c): array => [$c->value(), $c->problem === null ? null : $c->problem->result, $c->problem === null ? null : $c->problem->code], $reads);

        self::assertSame([
            [self::CODE, null, null],
            [self::CODE, null, null],
            [null, JobOutcome::RETRY, 'reply_unreadable'], // PV-T143: never another domain's code
            [null, JobOutcome::NEEDS_STAFF, 'auth_code_unreadable'],
            [null, JobOutcome::NEEDS_STAFF, 'auth_code_unreadable'],
            [null, JobOutcome::NEEDS_STAFF, 'domain_not_at_registrar'],
        ], $seen);
        self::assertStringNotContainsString(self::CODE, print_r($read, true));
        self::assertStringNotContainsString(self::CODE, (string) json_encode([$this->logger->records, $this->auditLog->events]));
    }

    public function testTransferOutStatusIsGoneOnlyWhenTheRegistrarSaysSo(): void
    {
        $this->transport
            ->expect('GET', '/domains/info', 200, ['domainName' => self::DOMAIN, 'status' => 'Active'])
            ->expect('GET', '/domains/info', 200, ['domainName' => self::DOMAIN, 'status' => 'WaitingForOutgoingTransfer'])
            ->expect('GET', '/domains/info', 200, ['domainName' => self::DOMAIN, 'status' => 11])
            ->expect('GET', '/domains/info', 200, ['domainName' => self::DOMAIN, 'status' => 'TransferredOut'])
            ->expectRaw('GET', '/domains/info', 404, '')
            ->expectRaw('GET', '/domains/info', 429, '');
        $r = $this->registrar();

        $seen = array_map(static function () use ($r): array {
            $status = $r->transferOutStatus(self::DOMAIN);

            return [$status->state, $status->problem === null ? null : $status->problem->code];
        }, range(1, 6));

        self::assertSame([
            [TransferOutStatus::NONE, null],
            [TransferOutStatus::PENDING, null],
            [TransferOutStatus::PENDING, null],
            [TransferOutStatus::GONE, null],
            [TransferOutStatus::PROBLEM, 'domain_not_at_registrar'], // PV-T144
            [TransferOutStatus::PROBLEM, 'rate_limited'],
        ], $seen);
    }

    /** PV-301: the transfer body has no privacy field, so the ordered privacy is set with the privacy call. */
    public function testPrivacyIsAppliedWithThePrivacyCall(): void
    {
        $this->transport->expect('POST', '/domains/privacy', 200, ['success' => true]);

        $outcome = $this->registrar()->applyPrivacy(self::DOMAIN, WhoisPrivacy::Private);

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame(['domainName' => self::DOMAIN, 'privacyStatus' => true], $this->transport->sent[0]['request']->json);
        self::assertSame('writes_disabled', $this->registrar(writes: false)->applyPrivacy(self::DOMAIN, WhoisPrivacy::Private)->code);
    }

    public function testReadsWorkWithWritesOff(): void
    {
        $this->transport->expect('GET', '/domains/info', 200, ['domainName' => self::DOMAIN, 'status' => 'Active']);

        self::assertSame(TransferOutStatus::NONE, $this->registrar(writes: false)->transferOutStatus(self::DOMAIN)->state);
    }
}
