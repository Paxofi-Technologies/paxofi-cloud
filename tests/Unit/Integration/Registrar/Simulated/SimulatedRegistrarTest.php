<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar\Simulated;

use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInRequest;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInStatus;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedRegistrar;
use PaxofiCloud\Tests\Unit\Integration\Registrar\DomainNameApi\DomainNameApiRegistrarTest;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-16, PV-T11, PV-150, PV-269. */
final class SimulatedRegistrarTest extends TestCase
{
    public function testItCanNeverBeBuiltInProduction(): void
    {
        $this->expectException(\LogicException::class);
        new SimulatedRegistrar('go54', 'production');
    }

    public function testItAnswersLikeARegistrarAndMarksItsDomainsSimulated(): void
    {
        $sim = new SimulatedRegistrar('go54', 'staging');
        $base = DomainNameApiRegistrarTest::request();
        $as = static fn (string $domain): RegistrationRequest => new RegistrationRequest($domain, 1, $base->registrant, []);

        self::assertTrue($sim->simulated());
        self::assertSame('go54', $sim->provider());
        $ok = $sim->register($as('shop.com.ng'));
        self::assertSame(JobOutcome::SUCCEEDED, $ok->result);
        self::assertMatchesRegularExpression('/^SIM-[0-9a-f]{16}$/', (string) $ok->providerRef);
        self::assertSame($ok->providerRef, $sim->find('shop.com.ng')->providerRef, 'the lookup finds what it registered');

        self::assertSame([JobOutcome::FAILED, 'registrar_refused'], [$sim->register($as('simulate-taken-x.com.ng'))->result, $sim->register($as('simulate-taken-x.com.ng'))->code]);
        $timeout = $sim->register($as('simulate-timeout-x.com.ng'));
        self::assertSame([JobOutcome::RETRY, true], [$timeout->result, $timeout->uncertain]);
        self::assertSame('registration_unconfirmed', $sim->find('simulate-timeout-x.com.ng')->code);
    }
    public function testItRenewsAndConfirmsLikeARegistrar(): void
    {
        $sim = new SimulatedRegistrar('go54', 'staging');
        $as = static fn (string $domain): RenewalRequest => new RenewalRequest($domain, 1, new \DateTimeImmutable('2027-03-01'));

        $ok = $sim->renew($as('shop.com.ng'));
        self::assertSame(JobOutcome::SUCCEEDED, $ok->result);
        self::assertMatchesRegularExpression('/^SIM-[0-9a-f]{16}$/', (string) $ok->providerRef);
        self::assertSame(JobOutcome::SUCCEEDED, $sim->confirm($as('shop.com.ng'))->result, 'the registry shows the new expiry');

        self::assertSame([JobOutcome::FAILED, 'registrar_refused'], [$sim->renew($as('simulate-taken-x.com.ng'))->result, $sim->renew($as('simulate-taken-x.com.ng'))->code]);
        $timeout = $sim->renew($as('simulate-timeout-x.com.ng'));
        self::assertSame([JobOutcome::RETRY, true], [$timeout->result, $timeout->uncertain]);
        $confirm = $sim->confirm($as('simulate-timeout-x.com.ng'));
        self::assertSame([JobOutcome::RETRY, 'renewal_unconfirmed'], [$confirm->result, $confirm->code], 'the old expiry is not a renewal');
    }

    public function testItTakesTransfersInWithTheTestNames(): void
    {
        $sim = new SimulatedRegistrar('domainnameapi', 'staging');
        $registrant = DomainNameApiRegistrarTest::request()->registrant;
        $request = static fn (string $domain): TransferInRequest => new TransferInRequest($domain, 'Code-12345', 1, WhoisPrivacy::Private, $registrant);

        self::assertSame(JobOutcome::SUCCEEDED, $sim->transfer($request('shop.com'))->result);
        self::assertSame(['failed', 'registrar_refused'], [$sim->transfer($request('simulate-taken-x.com'))->result, $sim->transfer($request('simulate-taken-x.com'))->code]);
        $timeout = $sim->transfer($request('simulate-timeout-x.com'));
        self::assertSame([JobOutcome::RETRY, true], [$timeout->result, $timeout->uncertain]);

        $done = $sim->transferStatus('shop.com');
        self::assertSame(TransferInStatus::COMPLETED, $done->state);
        self::assertNotNull($done->expiresAt);
        self::assertGreaterThan(new \DateTimeImmutable('+364 days'), $done->expiresAt);
        self::assertSame(TransferInStatus::NOT_FOUND, $sim->transferStatus('simulate-timeout-x.com')->state);
        self::assertSame(TransferInStatus::REJECTED, $sim->transferStatus('simulate-rejected-x.com')->state);
        self::assertSame(TransferInStatus::PENDING, $sim->transferStatus('simulate-pending-x.com')->state);
    }

    /** PV-283: lock, code and transfer-out status by test name. */
    public function testItLocksAndReadsCodesAndTransferOutStatus(): void
    {
        $registrar = new SimulatedRegistrar('domainnameapi', 'staging');
        self::assertSame('succeeded', $registrar->setLock('example.com', false)->result);
        self::assertSame('retry', $registrar->setLock('simulate-timeout-x.com', true)->result);
        $code = $registrar->authCode('example.com')->value();
        self::assertNotNull($code);
        self::assertNotSame($code, $registrar->authCode('example.com')->value(), 'a fresh code each read');
        self::assertNull($registrar->authCode('simulate-timeout-x.com')->value());
        self::assertSame('none', $registrar->transferOutStatus('example.com')->state);
        self::assertSame('pending', $registrar->transferOutStatus('simulate-pending-out-x.com')->state);
        self::assertSame('gone', $registrar->transferOutStatus('simulate-gone-x.com')->state);
    }
}
