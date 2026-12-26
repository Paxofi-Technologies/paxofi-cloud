<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar;

use PaxofiCloud\Application\Domains\Existing\RegistrarListFailed;
use PaxofiCloud\Application\Domains\Existing\RegistrarRenewalSetting;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Application\Registrar\RegistrarWritesDisabled;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiEnvironment;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiRenewalSetting;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipRenewalSetting;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Turning a registrar's own renewal off (THREAT-MODEL-EXISTING-DOMAINS.md ED-25, E-15). */
final class RenewalSettingTest extends TestCase
{
    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function setting(string $registrar, bool $writes = true): RegistrarRenewalSetting
    {
        $guard = new RegistrarWriteGuard($writes, AuditFixtures::trail());
        if ($registrar === 'spaceship') {
            $stored = json_encode(['api_key' => str_repeat('k', 20), 'api_secret' => str_repeat('s', 40)], JSON_THROW_ON_ERROR); // gitleaks:allow (fake test key)

            return new SpaceshipRenewalSetting(new SpaceshipClient($this->transport, new StaticCredentialSource(['spaceship-production' => $stored]), 'spaceship-production', $guard));
        }

        return new DomainNameApiRenewalSetting(new DomainNameApiClient($this->transport, new StaticCredentialSource(['domainnameapi-production' => '{"reseller_id":"abc","api_key":"abcdefgh12"}']), 'domainnameapi-production', DomainNameApiEnvironment::Live, $guard));
    }

    /** @return iterable<string, array{string, string, string, array<string, mixed>, string, string, mixed, mixed}> */
    public static function registrars(): iterable
    {
        yield 'DomainNameAPI' => ['domainnameapi', 'POST', '/domains/renewal-mode', ['domainName' => 'shop.com', 'renewalMode' => 2], '/domains/info', 'domainName', ['renewalMode', 'AutoExpire'], ['renewalMode', 'AutoRenew']];
        yield 'Spaceship' => ['spaceship', 'PUT', '/domains/shop.com/autorenew', ['isEnabled' => false], '/domains/shop.com', 'name', ['autoRenew', false], ['autoRenew', true]];
    }

    /**
     * @param array<string, mixed> $body
     * @param array{string, mixed} $off
     * @param array{string, mixed} $on
     */
    #[DataProvider('registrars')]
    public function testOnlyOffIsSentAndItIsReadAgain(string $registrar, string $method, string $path, array $body, string $info, string $name, array $off, array $on): void
    {
        $answers = [];
        foreach ([[$name => 'Shop.com', $off[0] => $off[1]], [$name => 'shop.com', $on[0] => $on[1]], [$name => 'shop.com', $off[0] => 'Something'], [$name => 'other.com', $off[0] => $off[1]], [$name => 'shop.com']] as $reply) {
            $this->transport->expect($method, $path, 204)->expect('GET', $info, 200, $reply);
            $answers[] = $this->setting($registrar)->turnOff('shop.com');
        }

        self::assertSame([true, false, false, false, false], $answers);
        foreach ($this->transport->sent as $i => $sent) {
            self::assertSame($i % 2 === 0 ? $body : null, $sent['request']->json);
        }
        $this->transport->assertScriptConsumed();
    }

    /**
     * @param array<string, mixed> $body
     * @param array{string, mixed} $off
     * @param array{string, mixed} $on
     */
    #[DataProvider('registrars')]
    public function testARefusalIsACodeAndNothingIsSentWhileChangesAreOff(string $registrar, string $method, string $path, array $body, string $info, string $name, array $off, array $on): void
    {
        $this->transport->expect($method, $path, 403)->expect($method, $path, 204)->expectRaw('GET', $info, 200, 'not json');
        $reasons = [];
        foreach ([1, 2] as $try) {
            try {
                $this->setting($registrar)->turnOff('shop.com');
            } catch (RegistrarListFailed $e) {
                $reasons[] = $e->reason;
            }
        }
        self::assertSame(['registrar_unauthorised', 'registrar_error'], $reasons);
        $this->transport->assertScriptConsumed();

        $this->expectException(RegistrarWritesDisabled::class);
        $this->setting($registrar, false)->turnOff('shop.com');
    }
}
