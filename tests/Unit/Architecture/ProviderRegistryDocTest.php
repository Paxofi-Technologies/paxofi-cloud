<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Architecture;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Contracts\DomainPriceFeed;
use PaxofiCloud\Application\Contracts\PaymentGateway;
use PaxofiCloud\Application\Domains\Contacts\DomainContactChanger;
use PaxofiCloud\Application\Domains\Contacts\DomainContacts;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainsAdmin;
use PaxofiCloud\Application\Domains\Existing\RegistrarDomainLister;
use PaxofiCloud\Application\Domains\Existing\RegistrarRenewalSetting;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerChanger;
use PaxofiCloud\Application\Domains\NameServers\NameServerHosts;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyChanger;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewal;
use PaxofiCloud\Application\Domains\Sync\DomainReader;
use PaxofiCloud\Application\Domains\Sync\VerificationReader;
use PaxofiCloud\Application\Domains\TransferIn\DomainTransferIn;
use PaxofiCloud\Application\Domains\TransferOut\DomainLocker;
use PaxofiCloud\Application\Domains\TransferOut\DomainTransferOut;
use PaxofiCloud\Application\Extensions\RegistrarChoice;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\TransferIn\DomainTransferrer;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PHPUnit\Framework\TestCase;

/** docs/engineering/PROVIDER-REGISTRY.md says what the code does (INT-01). */
final class ProviderRegistryDocTest extends TestCase
{
    private const array REGISTRAR_FOLDERS = ['domainnameapi' => 'DomainNameApi', 'go54' => 'Go54', 'namecheap' => 'Namecheap', 'dynadot' => 'Dynadot', 'spaceship' => 'Spaceship'];
    private const array GATEWAY_FOLDERS = ['paystack' => 'Paystack', 'flutterwave' => 'Flutterwave'];

    /** Capability => the registrars production may use it with, or null when every adapter that has it is used. */
    private const array CAPABILITIES = [
        DomainPriceFeed::class => null,
        AvailabilityChecker::class => null,
        DomainRegistrar::class => RegistrarChoice::REGISTERS,
        DomainRenewer::class => DomainRenewal::PRODUCTION_RENEWS,
        DomainNameServerChanger::class => NameServerHosts::REGISTRARS,
        DomainReader::class => null,
        DomainPrivacyChanger::class => WhoisPrivacy::FREE_PRIVACY,
        RegistrarDomainLister::class => null,
        RegistrarRenewalSetting::class => null,
        VerificationReader::class => null,
        DomainTransferrer::class => DomainTransferIn::PRODUCTION_TRANSFERS,
        DomainLocker::class => DomainTransferOut::PRODUCTION_LOCKS,
        DomainContactChanger::class => DomainContacts::PRODUCTION_CONTACTS,
    ];

    public function testTheRegistrarTableIsWhatTheCodeDoes(): void
    {
        $expected = [];
        foreach (self::CAPABILITIES as $interface => $production) {
            $row = [];
            foreach (self::REGISTRAR_FOLDERS as $registrar => $folder) {
                $built = array_filter(self::classes('src/Integration/Registrar/' . $folder), static fn (string $class): bool => is_a($class, $interface, true));
                $row[$registrar] = match (true) {
                    $built === [] => 'no',
                    $production === null || in_array($registrar, $production, true) => 'on',
                    default => 'built',
                };
            }
            $expected['`' . substr((string) strrchr($interface, '\\'), 1) . '`'] = $row;
        }
        self::assertSame($expected, self::table('Capability'));
    }

    public function testEveryRegistrarOfTheCodeIsInTheRegistry(): void
    {
        $here = array_keys(self::REGISTRAR_FOLDERS);
        self::assertEqualsCanonicalizing(RegistrarChoice::REGISTERS, $here);
        self::assertEqualsCanonicalizing(RegistrarChoice::RANKING, $here);
        self::assertEqualsCanonicalizing(array_keys(ExistingDomainsAdmin::REGISTRARS), $here);
        self::assertSame(['ng' => 'go54'], RegistrarChoice::ONLY_REGISTRAR);
        foreach (ExistingDomainsAdmin::REGISTRARS as $registrar => $listed) {
            self::assertSame($listed ? 'on' : 'no', self::table('Capability')['`RegistrarDomainLister`'][$registrar] ?? null, $registrar);
        }
    }

    public function testTheGatewayTableIsWhatTheCodeDoes(): void
    {
        self::assertEqualsCanonicalizing(array_column(Gateway::cases(), 'value'), array_keys(self::GATEWAY_FOLDERS));
        $table = self::table('');
        foreach (Gateway::cases() as $gateway) {
            $adapters = array_filter(self::classes('src/Integration/Payments/' . self::GATEWAY_FOLDERS[$gateway->value]), static fn (string $class): bool => is_a($class, PaymentGateway::class, true));
            self::assertCount(1, $adapters, $gateway->value);
            $currencies = array_filter(Currency::cases(), static fn (Currency $c): bool => $gateway->collects($c));
            self::assertSame(implode(', ', array_column($currencies, 'value')), $table['Currencies we collect'][$gateway->value] ?? null);
            $minimum = $gateway->minimum(Currency::NGN);
            self::assertSame($minimum === null ? 'none published' : number_format($minimum->minorUnits / 100, 2, '.', ''), $table['Smallest NGN payment we send'][$gateway->value] ?? null);
        }
    }

    public function testEveryProviderHasAConnectionAndAHealthCheck(): void
    {
        $here = [...array_keys(self::REGISTRAR_FOLDERS), ...array_keys(self::GATEWAY_FOLDERS)];
        self::assertSame([], array_diff($here, array_column(ProviderConnection::cases(), 'value')));
        self::assertSame([], array_diff($here, array_column(MonitoredService::cases(), 'value')));
    }

    /** @return list<class-string> */
    private static function classes(string $folder): array
    {
        $root = dirname(__DIR__, 3) . '/';
        $classes = [];
        foreach (glob($root . $folder . '/*.php') ?: [] as $file) {
            $class = 'PaxofiCloud\\' . str_replace('/', '\\', substr($file, strlen($root . 'src/'), -4));
            self::assertTrue(class_exists($class) || interface_exists($class) || enum_exists($class), $class);
            /** @var class-string $class */
            $classes[] = $class;
        }
        self::assertNotSame([], $classes, $folder);

        return $classes;
    }

    /** @return array<string, array<string, string>> row => column => cell, of the table whose first heading is $first */
    private static function table(string $first): array
    {
        $lines = file(dirname(__DIR__, 3) . '/docs/engineering/PROVIDER-REGISTRY.md', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        $columns = null;
        $rows = [];
        foreach ($lines as $line) {
            $cells = str_starts_with($line, '|') ? array_map(trim(...), explode('|', trim($line, '|'))) : null;
            if ($columns === null) {
                $columns = $cells !== null && $cells[0] === $first ? array_slice($cells, 1) : null;
            } elseif ($cells === null) {
                break;
            } elseif (!str_starts_with($cells[0], '---')) {
                self::assertCount(count($columns) + 1, $cells, $line);
                $rows[$cells[0]] = array_combine($columns, array_slice($cells, 1));
            }
        }
        self::assertNotNull($columns, 'No table starting with "' . $first . '".');

        return $rows;
    }
}
