<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Rdap;

use PaxofiCloud\Application\Contracts\RdapDirectory;
use PaxofiCloud\Application\Domains\Dns\Cleanup\RegistryDelegation;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Rdap\RdapNameServers;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING PV-349: the registry's name servers, read from RDAP. */
final class RdapNameServersTest extends TestCase
{
    private const string SERVER = 'https://rdap.verisign.com/com/v1';

    public function testReadsTheNameServersTheRegistryListsForTheDomain(): void
    {
        $body = (string) json_encode(['ldhName' => 'EXAMPLE.COM', 'nameservers' => [['ldhName' => 'NS1.PAXOFICLOUD.COM.'], ['ldhName' => 'ns2.paxoficloud.com'], ['ldhName' => 'ns2.paxoficloud.com']]]);
        $transport = (new FakeProviderTransport())->expectRaw('GET', '/domain/example.com', 200, $body);
        $reader = new RdapNameServers(self::directory(), static function (ProviderEndpoint $endpoint) use ($transport): FakeProviderTransport {
            self::assertSame('rdap.verisign.com', $endpoint->host, 'one server allow-listed per call');

            return $transport;
        });

        $delegation = $reader->delegation('example.com');

        self::assertSame(RegistryDelegation::DELEGATED, $delegation->kind);
        self::assertSame(['ns1.paxoficloud.com', 'ns2.paxoficloud.com'], $delegation->hosts);
        self::assertTrue($delegation->usesOurNameServers());
    }

    public function testNotFoundIsNotRegisteredAndOtherNameServersAreNotOurs(): void
    {
        $gone = (new FakeProviderTransport())->expectRaw('GET', '/domain/example.com', 404, '{"errorCode":404}');
        self::assertSame(RegistryDelegation::NOT_REGISTERED, (new RdapNameServers(self::directory(), static fn (): FakeProviderTransport => $gone))->delegation('example.com')->kind);

        $moved = (new FakeProviderTransport())->expectRaw('GET', '/domain/example.com', 200, (string) json_encode(['ldhName' => 'example.com', 'nameservers' => [['ldhName' => 'ns1.other-host.net']]]));
        $delegation = (new RdapNameServers(self::directory(), static fn (): FakeProviderTransport => $moved))->delegation('example.com');
        self::assertSame(RegistryDelegation::DELEGATED, $delegation->kind);
        self::assertFalse($delegation->usesOurNameServers());
    }

    public function testAnythingUnexpectedIsUnknownSoNoZoneIsRemovedOnIt(): void
    {
        $cases = [
            'another domain' => (string) json_encode(['ldhName' => 'other.com', 'nameservers' => []]),
            'no name' => (string) json_encode(['nameservers' => []]),
            'bad host' => (string) json_encode(['ldhName' => 'example.com', 'nameservers' => [['ldhName' => 'ns1 evil']]]),
            'host not a string' => (string) json_encode(['ldhName' => 'example.com', 'nameservers' => [['ldhName' => 5]]]),
            'list is an object' => (string) json_encode(['ldhName' => 'example.com', 'nameservers' => ['a' => ['ldhName' => 'ns1.x.net']]]),
            'too many' => (string) json_encode(['ldhName' => 'example.com', 'nameservers' => array_fill(0, 14, ['ldhName' => 'ns1.x.net'])]),
            'not json' => '<html>',
        ];
        foreach ($cases as $label => $body) {
            self::assertSame(RegistryDelegation::UNKNOWN, RdapNameServers::read('example.com', $body)->kind, $label);
        }
        $error = (new FakeProviderTransport())->expectRaw('GET', '/domain/example.com', 503, '');
        self::assertSame(RegistryDelegation::UNKNOWN, (new RdapNameServers(self::directory(), static fn (): FakeProviderTransport => $error))->delegation('example.com')->kind);
        $failing = (new FakeProviderTransport())->expectFailure('GET', '/domain/example.com');
        self::assertSame(RegistryDelegation::UNKNOWN, (new RdapNameServers(self::directory(), static fn (): FakeProviderTransport => $failing))->delegation('example.com')->kind);
        self::assertSame(RegistryDelegation::UNKNOWN, (new RdapNameServers(self::directory(null)))->delegation('example.com')->kind, 'no RDAP server for the extension');
    }

    private static function directory(?string $server = self::SERVER): RdapDirectory
    {
        return new class ($server) implements RdapDirectory {
            public function __construct(private ?string $server)
            {
            }

            public function serverFor(string $tld): ?string
            {
                return $this->server;
            }
        };
    }
}
