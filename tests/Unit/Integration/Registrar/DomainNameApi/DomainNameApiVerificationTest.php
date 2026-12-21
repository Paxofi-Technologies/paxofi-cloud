<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiEnvironment;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiRegistrar;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\TestCase;

/**
 * DomainNameAPI registrant verification status, from the OTE read of 21 Dec
 * 2026 (THREAT-MODEL-PROVISIONING.md PV-331). The replies below have the OTE
 * shape; the address and name are replaced.
 */
final class DomainNameApiVerificationTest extends TestCase
{
    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function registrar(bool $writes = false): DomainNameApiRegistrar
    {
        $guard = new RegistrarWriteGuard($writes, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-21T09:00:00Z')), new RecordingLogger()));
        $credentials = new StaticCredentialSource(['domainnameapi-production' => '{"reseller_id":"abc","api_key":"abcdefgh12"}']);

        return new DomainNameApiRegistrar(new DomainNameApiClient($this->transport, $credentials, 'domainnameapi-production', DomainNameApiEnvironment::Live, $guard));
    }

    /**
     * @param list<array<string, mixed>> $contacts
     * @return array<string, mixed>
     */
    private static function info(array $contacts): array
    {
        return ['domainName' => 'paxofi-test.com', 'expirationDate' => '2027-12-21T00:13:33.528815', 'contacts' => $contacts];
    }

    /** @return array<string, mixed> */
    private static function row(string $created, bool $verified, string $type = 'Email'): array
    {
        return [
            'ownerName' => 'Jane Doe', 'fieldValue' => 'jane@example.com', 'fieldType' => $type,
            'tokenExpireDate' => '2026-12-05T00:00:08.8236871+03:00', 'resendDate' => '2026-10-06T00:00:19.9346028+03:00',
            'resendRetryCount' => 100, 'lastAttemptDate' => '2026-10-06T00:00:19.934603+03:00', 'attemptNumber' => 1,
            'operationStatus' => 'Completed', 'createdDate' => $created,
            'userVerificationDate' => $verified ? '2026-10-06T07:23:34.1302793+03:00' : null, 'isUserVerified' => $verified,
        ];
    }

    public function testTheDomainReadGivesTheOneRegistrantHandleAndNothingElse(): void
    {
        $contact = static fn (string $type, mixed $handle): array => ['contactType' => $type, 'handle' => $handle, 'eMail' => 'jane@example.com'];
        $this->transport
            ->expect('GET', '/domains/info', 200, self::info([$contact('Admin', 'D-1'), $contact('Registrant', 'D-214680265999'), $contact('Tech', 'D-1')]))
            ->expect('GET', '/domains/info', 200, self::info([$contact('Admin', 'D-1')]))
            ->expect('GET', '/domains/info', 200, self::info([$contact('Registrant', 'D-1'), $contact('registrant', 'D-2')]))
            ->expect('GET', '/domains/info', 200, self::info([$contact('Registrant', 'D 1; drop')]))
            ->expect('GET', '/domains/info', 200, self::info([$contact('Registrant', ['D-1'])]));
        $expected = ['D-214680265999', null, null, null, null];
        foreach ($expected as $i => $want) {
            $reading = $this->registrar()->readDomain('paxofi-test.com', new \DateTimeImmutable('2027-12-21'));
            self::assertSame(['found', $want], [$reading->outcome, $reading->registrantHandle], "reply {$i}");
        }
    }

    public function testTheCheckIsAReadEvenWithWritesOffAndTheNewestEmailRowDecides(): void
    {
        $this->transport
            ->expect('GET', '/contacts/verification/check', 200, ['results' => [self::row('2026-10-06T00:00:08.8239317+03:00', true)]], ['HandleCode' => 'D-214680265999'])
            ->expect('GET', '/contacts/verification/check', 200, ['results' => [
                self::row('2026-10-06T00:00:08+03:00', true),
                self::row('2026-12-20T00:00:08+03:00', false),
                self::row('2026-12-21T00:00:08+03:00', true, 'Phone'),
            ]]);

        $first = $this->registrar()->readVerification('paxofi-test.com', 'D-214680265999');
        self::assertNotNull($first);
        self::assertSame([true, '2026-10-06T04:23:34+00:00'], [$first->verified, $first->verifiedAt?->format(\DATE_ATOM)]);
        $second = $this->registrar()->readVerification('paxofi-test.com', 'D-214680265999');
        self::assertNotNull($second);
        self::assertSame([false, null], [$second->verified, $second->verifiedAt], 'a newer, unconfirmed address wins');
        self::assertSame('GET', $this->transport->sent[0]['request']->method);
    }

    public function testAnythingElseIsUnknown(): void
    {
        $noAnswer = self::row('2026-10-06T00:00:08+03:00', true);
        unset($noAnswer['isUserVerified']);
        $this->transport
            ->expect('GET', '/contacts/verification/check', 200, ['results' => []])
            ->expect('GET', '/contacts/verification/check', 200, ['results' => [self::row('2026-10-06T00:00:08+03:00', true, 'Phone')]])
            ->expect('GET', '/contacts/verification/check', 200, ['results' => [$noAnswer]])
            ->expect('GET', '/contacts/verification/check', 200, ['results' => [self::row('yesterday', true)]])
            ->expect('GET', '/contacts/verification/check', 200, ['other' => true])
            ->expect('GET', '/contacts/verification/check', 404, null)
            ->expect('GET', '/contacts/verification/check', 429, null)
            ->expectFailure('GET', '/contacts/verification/check');
        for ($i = 0; $i < 8; $i++) {
            self::assertNull($this->registrar()->readVerification('paxofi-test.com', 'D-1'), "reply {$i}");
        }
    }
}
