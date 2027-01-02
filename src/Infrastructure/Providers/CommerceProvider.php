<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Providers;

use PaxofiCloud\Application\Contracts\AccountRoles;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainClaims;
use PaxofiCloud\Application\Domains\Restore\DomainRestoreRequests;
use PaxofiCloud\Application\Hosting\HostingComeback;
use PaxofiCloud\Application\Hosting\HostingCreditRenewal;
use PaxofiCloud\Application\Hosting\HostingRenewalInvoices;
use PaxofiCloud\Application\Operations\Switches\OrderLevels;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Http\Controllers\ExistingDomainClaimsController;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainClaimStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingClosureStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingCreditRenewalStore;
use PaxofiCloud\Infrastructure\Identity\Argon2idPasswordHasher;
use PaxofiCloud\Infrastructure\Identity\MysqlEmailChangeStore;
use PaxofiCloud\Infrastructure\Identity\MysqlMfaResetStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainRestoreRequestStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningAlertStore;
use PaxofiCloud\Infrastructure\Database\MysqlNamedLock;
use PaxofiCloud\Application\Domains\PrivateExtensions;
use PaxofiCloud\Infrastructure\Monitoring\RedisServiceCallLog;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use Paxofi\Core\Application;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Container;
use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\Provider;
use Paxofi\Core\Contracts\RedisClient;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Pricing\FxRateUpdater;
use PaxofiCloud\Domain\Pricing\FxRatePolicy;
use PaxofiCloud\Infrastructure\Pricing\MysqlFxRateStore;
use PaxofiCloud\Integration\Fx\ExchangeRateApiSource;
use PaxofiCloud\Integration\Payments\SignedGatewayWebhooks;
use PaxofiCloud\Integration\Provider\Http\ProviderHttpClient;
use PaxofiCloud\Application\Catalogue\PublicCatalogue;
use PaxofiCloud\Application\Contracts\CatalogueStore;
use PaxofiCloud\Application\Cart\DomainCart;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Hosting\CustomerHosting;
use PaxofiCloud\Application\Hosting\HostingCart;
use PaxofiCloud\Application\Hosting\HostingCheckout;
use PaxofiCloud\Application\Hosting\HostingDomains;
use PaxofiCloud\Application\Hosting\HostingOffers;
use PaxofiCloud\Application\Hosting\HostingSales;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingSalesStore;
use PaxofiCloud\Application\Hosting\HostingPlanChanges;
use PaxofiCloud\Application\Hosting\HostingRenewalChoice;
use PaxofiCloud\Http\Controllers\CartController;
use PaxofiCloud\Http\Controllers\CustomerHostingController;
use PaxofiCloud\Http\Controllers\HostingOrderController;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingDomainStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingPlanStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingRenewalStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingOpeningStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingPlanChangeStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingReadingStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingServerStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingServiceStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingSuspensionStore;
use PaxofiCloud\Infrastructure\Hosting\SodiumHostingLinks;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Billing\BillingDetailsService;
use PaxofiCloud\Http\Controllers\BillingDetailsController;
use PaxofiCloud\Application\Checkout\Checkout;
use PaxofiCloud\Http\Controllers\CheckoutController;
use PaxofiCloud\Http\Controllers\OrdersController;
use PaxofiCloud\Http\Controllers\DomainsController;
use PaxofiCloud\Http\Controllers\DomainTransfersController;
use PaxofiCloud\Http\Controllers\DomainContactsController;
use PaxofiCloud\Http\Controllers\DomainTransferOutController;
use PaxofiCloud\Application\Domains\Contacts\DomainContacts;
use PaxofiCloud\Application\Domains\TransferOut\DomainTransferOut;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainContactStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainLocks;
use PaxofiCloud\Application\Domains\TransferIn\DomainTransferIn;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainTransfersIn;
use PaxofiCloud\Infrastructure\Secrets\SealedBox;
use PaxofiCloud\Infrastructure\Secrets\SealedTransferCodes;
use PaxofiCloud\Http\Controllers\DnsController;
use PaxofiCloud\Application\Domains\Dns\DomainDns;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDnsAccess;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomains;
use PaxofiCloud\Http\Controllers\OutsideDomainsController;
use PaxofiCloud\Infrastructure\Domains\MysqlOutsideDomainStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDnsZoneStore;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacy;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewal;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServers;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainNameServerStore;
use PaxofiCloud\Application\Identity\SignIn\SignInAlerts;
use PaxofiCloud\Application\Identity\Mfa\MfaSettings;
use PaxofiCloud\Http\Controllers\DocumentsController;
use PaxofiCloud\Application\Billing\Documents\InvoicePdfs;
use PaxofiCloud\Infrastructure\Billing\MysqlSellerDetailsStore;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Infrastructure\Billing\MysqlInvoiceDocumentStore;
use PaxofiCloud\Http\Controllers\BankTransferController;
use PaxofiCloud\Http\Controllers\CreditTopUpController;
use PaxofiCloud\Http\Controllers\PaymentsController;
use PaxofiCloud\Http\Controllers\WebhookController;
use PaxofiCloud\Application\Payments\WebhookReceiver;
use PaxofiCloud\Infrastructure\Payments\MysqlGatewayEventStore;
use PaxofiCloud\Infrastructure\Payments\MysqlWebhookStatusStore;
use PaxofiCloud\Infrastructure\Secrets\CredentialTable;
use PaxofiCloud\Infrastructure\Secrets\KeyRing;
use PaxofiCloud\Infrastructure\Secrets\MysqlProviderCredentialStore;
use PaxofiCloud\Infrastructure\Secrets\SecretCipher;
use PaxofiCloud\Application\Payments\CreditTopUps;
use PaxofiCloud\Application\Payments\Transfers\BankTransferAccounts;
use PaxofiCloud\Application\Payments\TopUpLimitAlert;
use PaxofiCloud\Application\Payments\InvoicePayments;
use PaxofiCloud\Application\Payments\OrderCancellation;
use PaxofiCloud\Infrastructure\Payments\MysqlBankTransferStore;
use PaxofiCloud\Infrastructure\Payments\MysqlCreditTopUpStore;
use PaxofiCloud\Infrastructure\Payments\MysqlInvoiceExpiryStore;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentFeeSettingsStore;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentAttemptStore;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use Paxofi\Core\Contracts\Configuration;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Infrastructure\Billing\MysqlBillingStore;
use PaxofiCloud\Infrastructure\Billing\MysqlTaxRateStore;
use PaxofiCloud\Http\Controllers\CatalogueController;
use PaxofiCloud\Http\Controllers\DomainCheckController;
use PaxofiCloud\Http\Controllers\DomainPricesController;
use PaxofiCloud\Http\Controllers\DomainSearchController;
use PaxofiCloud\Http\Controllers\HostingPlanChangeController;
use PaxofiCloud\Application\Domains\DomainPriceList;
use PaxofiCloud\Application\Domains\RegistrarCheck;
use PaxofiCloud\Application\Domains\DomainSearch;
use PaxofiCloud\Application\Domains\RdapAvailability;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainSearchSettingsStore;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Infrastructure\Domains\CachedRdapDirectory;
use PaxofiCloud\Infrastructure\Extensions\MysqlExtensionSettingsStore;
use PaxofiCloud\Infrastructure\Registrar\MysqlDomainCostStore;
use PaxofiCloud\Integration\Rdap\RdapBootstrap;
use PaxofiCloud\Integration\Rdap\RdapLookup;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapClient;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotClient;
use PaxofiCloud\Integration\Registrar\Go54\Go54Client;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Infrastructure\Catalogue\MysqlCatalogueStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\RateLimit\RedisRateLimiter;
use PaxofiCloud\Infrastructure\Time\SystemClock;
use PaxofiCloud\Application\Contracts\AccountCredit;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenew;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenewStore;
use PaxofiCloud\Application\Domains\Contacts\RegistrantNotices;
use PaxofiCloud\Infrastructure\Domains\ContactVault;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAutoRenewStore;
use PaxofiCloud\Infrastructure\Identity\MysqlAccountOwners;
use PaxofiCloud\Infrastructure\Payments\MysqlAccountCredit;

/** Catalogue, pricing, cart and checkout wiring (Sprint 2; commerce threat model). */
final class CommerceProvider implements Provider
{
    public function register(Application $application): void
    {
        $container = $application->container();
        $container->singleton(CatalogueStore::class, static fn (Container $c): CatalogueStore => new MysqlCatalogueStore(Resolve::get($c, Repository::class)));
        $container->singleton(PublicCatalogue::class, static fn (Container $c): PublicCatalogue => new PublicCatalogue(Resolve::get($c, CatalogueStore::class), new SystemClock(), Resolve::get($c, HostingOffers::class)));
        $container->singleton(CatalogueController::class, static fn (Container $c): CatalogueController => new CatalogueController(
            Resolve::get($c, PublicCatalogue::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
        ));
        // Customer domain search (THREAT-MODEL-DOMAIN-SEARCH.md): RDAP pre-check and our selling prices; no registrar call, no key.
        $container->singleton(ExtensionQuotes::class, static fn (Container $c): ExtensionQuotes => self::extensionQuotes($c));
        $container->singleton(DomainSearchController::class, static function (Container $c): DomainSearchController {
            $redis = Resolve::get($c, RedisClient::class);

            return new DomainSearchController(new DomainSearch(
                Resolve::get($c, ExtensionQuotes::class),
                self::rdapAvailability($redis),
                new RedisRateLimiter($redis),
                new MysqlDomainSearchSettingsStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            ));
        });
        // Registrar availability check (DS-13): the web tier only queues names; the provider worker answers.
        $container->singleton(DomainCheckController::class, static fn (Container $c): DomainCheckController => new DomainCheckController(new RegistrarCheck(
            Resolve::get($c, ExtensionQuotes::class),
            Resolve::get($c, RedisClient::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
        )));
        // Hosting orders (THREAT-MODEL-HOSTING.md HO-7, HO-8): the web tier reads our database only; the worker reads DNS.
        $container->singleton(HostingOffers::class, static function (Container $c): HostingOffers {
            [$connection, $repository, $transactions] = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)];

            return new HostingOffers(
                new MysqlHostingPlanStore($connection, $repository, $transactions, Resolve::get($c, CatalogueStore::class)),
                new MysqlHostingServerStore($connection, $repository, $transactions),
                new SystemClock(),
                // HO-93: the "Hosting sales" switch.
                new HostingSales(new MysqlHostingSalesStore($connection, $repository)),
            );
        });
        $container->singleton(HostingDomains::class, static function (Container $c): HostingDomains {
            $configuration = Resolve::get($c, Configuration::class);
            $reserved = $configuration->get('app.hosting_reserved_domains');
            $suffix = $configuration->get('app.hosting_server_suffix');

            return new HostingDomains(
                new MysqlHostingDomainStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                Resolve::get($c, ExtensionQuotes::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new SystemClock(),
                array_values(array_filter([...(is_array($reserved) ? $reserved : []), $suffix], static fn (mixed $name): bool => is_string($name) && $name !== '')),
            );
        });
        $container->singleton(HostingCart::class, static fn (Container $c): HostingCart => new HostingCart(
            Resolve::get($c, RedisClient::class),
            Resolve::get($c, HostingOffers::class),
            Resolve::get($c, HostingDomains::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
        ));
        $container->singleton(HostingOrderController::class, static fn (Container $c): HostingOrderController => new HostingOrderController(
            Resolve::get($c, HostingOffers::class),
            Resolve::get($c, HostingDomains::class),
            Resolve::get($c, Sessions::class),
        ));
        // Changing plan (HO-40 to HO-43): prices and orders here; the provider worker checks and applies.
        $container->singleton(HostingPlanChangeController::class, static function (Container $c): HostingPlanChangeController {
            $terms = Resolve::get($c, Configuration::class)->get('identity.terms_version');
            [$connection, $repository, $transactions] = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)];

            [$changes, $renewals, $billing] = [new MysqlHostingPlanChangeStore($connection, $repository, $transactions), new MysqlHostingRenewalStore($connection, $repository, $transactions), new MysqlBillingStore($connection, $repository)];
            $invoices = new MysqlInvoiceExpiryStore($connection, $repository, $transactions, Resolve::get($c, MysqlLedger::class));
            [$lock, $limiter, $audit, $clock] = [new MysqlNamedLock($repository), new RedisRateLimiter(Resolve::get($c, RedisClient::class)), Resolve::get($c, AuditTrail::class), new SystemClock()];

            return new HostingPlanChangeController(new HostingPlanChanges(
                $changes,
                Resolve::get($c, HostingOffers::class),
                new MysqlHostingServerStore($connection, $repository, $transactions),
                $billing,
                new MysqlTaxRateStore($connection, $repository),
                Resolve::get($c, MysqlOrderStore::class),
                $renewals,
                $invoices,
                $lock,
                $limiter,
                $audit,
                $clock,
                is_string($terms) ? $terms : '',
            ), new HostingRenewalChoice($changes, $renewals, new MysqlHostingSuspensionStore($connection, $repository, $transactions), $invoices, $billing, $lock, $limiter, $audit, $clock), new HostingCreditRenewal(
                new MysqlHostingCreditRenewalStore($connection, $repository, $transactions),
                $billing,
                Resolve::get($c, AccountCredit::class),
                $limiter,
                $audit,
                $clock,
                is_string($terms) ? $terms : '',
            ), new HostingComeback(
                new MysqlHostingClosureStore($connection, $repository, $transactions),
                $renewals,
                new HostingRenewalInvoices($renewals, new MysqlHostingPlanStore($connection, $repository, $transactions, Resolve::get($c, CatalogueStore::class)), $billing, new MysqlTaxRateStore($connection, $repository), Resolve::get($c, MysqlOrderStore::class), $audit, is_string($terms) ? $terms : ''),
                $billing,
                $lock,
                $limiter,
                $audit,
                $clock,
            ), Resolve::get($c, Sessions::class));
        });
        // My hosting (HO-16): the web tier asks and hands over a sealed link; only the worker calls a server.
        $container->singleton(CustomerHostingController::class, static fn (Container $c): CustomerHostingController => new CustomerHostingController(
            new CustomerHosting(
                new MysqlHostingServiceStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                new MysqlHostingOpeningStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new SodiumHostingLinks(),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
                new MysqlHostingReadingStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new MysqlDomainPrivacyStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
            ),
            Resolve::get($c, Sessions::class),
        ));
        // Signed-in domain cart (CD-20): lines only, re-quoted on every read.
        $container->singleton(CartController::class, static fn (Container $c): CartController => new CartController(
            new DomainCart(Resolve::get($c, RedisClient::class), Resolve::get($c, ExtensionQuotes::class), new RedisRateLimiter(Resolve::get($c, RedisClient::class))),
            Resolve::get($c, Sessions::class),
            Resolve::get($c, HostingCart::class),
        ));
        // Billing details and the tax table (CD-21, CD-22): the session's account only.
        $container->singleton(BillingDetailsController::class, static fn (Container $c): BillingDetailsController => new BillingDetailsController(
            new BillingDetailsService(
                new MysqlBillingStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new MysqlTaxRateStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
            ),
            Resolve::get($c, Sessions::class),
            Resolve::get($c, AccountCredit::class),
        ));
        // Ledger (PY-13): append-only journal; invoices post their issue entry in the placing transaction.
        $container->singleton(MysqlLedger::class, static fn (Container $c): MysqlLedger => new MysqlLedger(
            Resolve::get($c, Connection::class),
            Resolve::get($c, Repository::class),
            Resolve::get($c, TransactionManager::class),
        ));
        $container->singleton(MysqlOrderStore::class, static fn (Container $c): MysqlOrderStore => new MysqlOrderStore(
            Resolve::get($c, Connection::class),
            Resolve::get($c, Repository::class),
            Resolve::get($c, TransactionManager::class),
            Resolve::get($c, MysqlLedger::class),
        ));
        // Checkout and orders (CD-23…CD-26): server cart, registrar re-check by the worker, one-transaction placement.
        $container->singleton(CheckoutController::class, static function (Container $c): CheckoutController {
            $redis = Resolve::get($c, RedisClient::class);
            $limiter = new RedisRateLimiter($redis);
            $quotes = Resolve::get($c, ExtensionQuotes::class);
            $terms = Resolve::get($c, Configuration::class)->get('identity.terms_version');

            return new CheckoutController(new Checkout(
                new DomainCart($redis, $quotes, $limiter),
                $quotes,
                new RegistrarCheck($quotes, $redis, $limiter),
                new MysqlBillingStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new MysqlTaxRateStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                Resolve::get($c, MysqlOrderStore::class),
                $redis,
                $limiter,
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
                is_string($terms) ? $terms : '',
                new HostingCheckout(Resolve::get($c, HostingCart::class), Resolve::get($c, HostingOffers::class), Resolve::get($c, HostingDomains::class)),
            ), Resolve::get($c, Sessions::class));
        });
        // Orders, and the owner's cancel of an unpaid order (payments PY-16, PT-23, PT-24).
        $container->singleton(OrdersController::class, static function (Container $c): OrdersController {
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);

            return new OrdersController(
                Resolve::get($c, MysqlOrderStore::class),
                Resolve::get($c, Sessions::class),
                new OrderCancellation(
                    new MysqlInvoiceExpiryStore($connection, $repository, Resolve::get($c, TransactionManager::class), Resolve::get($c, MysqlLedger::class)),
                    new MysqlBillingStore($connection, $repository),
                    new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                    Resolve::get($c, AuditTrail::class),
                    new SystemClock(),
                ),
            );
        });
        // Provisioning PV-41 to PV-47, PV-231: staff hear about orders that need them (the workers and the restore request).
        $container->singleton(ProvisioningStaffAlerts::class, static function (Container $c): ProvisioningStaffAlerts {
            $redis = Resolve::get($c, RedisClient::class);

            return new ProvisioningStaffAlerts(
                new MysqlProvisioningAlertStore(Resolve::get($c, Repository::class)),
                Resolve::get($c, StaffDirectory::class),
                Resolve::get($c, EmailOutbox::class),
                $redis,
                new RedisRateLimiter($redis),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
                Resolve::get($c, Logger::class),
            );
        });
        // Renewal (THREAT-MODEL-PROVISIONING.md §4.18): an ordinary order at the holding registrar. Shared by the
        // customer's own renewals and the auto-renew run (PV-238), so both use the same price, lock and checks.
        $container->singleton(DomainRenewal::class, static function (Container $c): DomainRenewal {
            $config = Resolve::get($c, Configuration::class);
            $terms = $config->get('identity.terms_version');
            $env = $config->get('app.env');

            return new DomainRenewal(
                new MysqlDomainPrivacyStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                Resolve::get($c, ExtensionQuotes::class),
                new MysqlBillingStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new MysqlTaxRateStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                Resolve::get($c, MysqlOrderStore::class),
                new MysqlNamedLock(Resolve::get($c, Repository::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
                is_string($terms) ? $terms : '',
                self::switchedOn($c, OperatingSwitch::Renewals, DomainRenewal::renewableIn(is_string($env) ? $env : '')),
            );
        });
        // Transfer in (THREAT-MODEL-PROVISIONING.md §4.32): an ordinary order; the code is sealed to the provider
        // worker's intake key (PV-261), so this tier can store it but never read it back. Without the key, no transfers.
        $container->singleton(DomainTransfersController::class, static function (Container $c): DomainTransfersController {
            $config = Resolve::get($c, Configuration::class);
            $terms = $config->get('identity.terms_version');
            $env = $config->get('app.env');
            $publicKey = getenv('CREDENTIAL_INTAKE_PUBLIC_KEY');

            return new DomainTransfersController(new DomainTransferIn(
                new MysqlDomainTransfersIn(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                Resolve::get($c, ExtensionQuotes::class),
                new MysqlBillingStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new MysqlTaxRateStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                Resolve::get($c, MysqlOrderStore::class),
                new MysqlNamedLock(Resolve::get($c, Repository::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
                is_string($terms) ? $terms : '',
                self::switchedOn($c, OperatingSwitch::TransfersIn, DomainTransferIn::transferableIn(is_string($env) ? $env : '')),
                is_string($publicKey) && $publicKey !== '' ? new SealedTransferCodes(SealedBox::forSealing($publicKey)) : null,
            ), Resolve::get($c, Sessions::class));
        });
        // Account credit (THREAT-MODEL-PAYMENTS.md §16): read from the ledger, spent only by the auto-renew run.
        $container->singleton(AccountCredit::class, static fn (Container $c): AccountCredit => new MysqlAccountCredit(
            Resolve::get($c, Connection::class),
            Resolve::get($c, Repository::class),
            Resolve::get($c, TransactionManager::class),
            Resolve::get($c, MysqlLedger::class),
        ));
        // Auto-renew choices and runs (THREAT-MODEL-PROVISIONING.md §4.29).
        $container->singleton(DomainAutoRenewStore::class, static fn (Container $c): DomainAutoRenewStore => new MysqlDomainAutoRenewStore(
            Resolve::get($c, Connection::class),
            Resolve::get($c, Repository::class),
            Resolve::get($c, TransactionManager::class),
        ));
        // The customer's domains and their WHOIS privacy (THREAT-MODEL-PROVISIONING.md PV-114 to PV-117): changes are queued, never sent from here.
        $container->singleton(DomainsController::class, static function (Container $c): DomainsController {
            $domains = new MysqlDomainPrivacyStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class));
            $terms = Resolve::get($c, Configuration::class)->get('identity.terms_version');
            $renewal = Resolve::get($c, DomainRenewal::class);

            return new DomainsController(new DomainPrivacy(
                $domains,
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ), Resolve::get($c, Sessions::class), $renewal, new DomainNameServers(
                // Name server changes (THREAT-MODEL-PROVISIONING.md §4.21): queued for the provider worker.
                new MysqlDomainNameServerStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class), $domains),
                $domains,
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                Resolve::get($c, SignInAlerts::class),
                // PV-345: held for 48 hours after an owner address change (T-70) or a support-led two-step recovery (T-81).
                new MysqlEmailChangeStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new MysqlMfaResetStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                // PV-387: the account owner is told as well as the member who asked.
                new MysqlAccountOwners(Resolve::get($c, Repository::class)),
            ), Resolve::get($c, MfaSettings::class), new DomainRestoreRequests(
                // Restore requests (THREAT-MODEL-PROVISIONING.md §4.28): a row and a staff alert, no money, no registrar call.
                $domains,
                new MysqlDomainRestoreRequestStore(Resolve::get($c, Connection::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, ProvisioningStaffAlerts::class),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
            ), new DomainAutoRenew(
                // Auto-renew from credit (THREAT-MODEL-PROVISIONING.md PV-236, PV-243): the choice only; the run pays.
                $domains,
                Resolve::get($c, DomainAutoRenewStore::class),
                $renewal,
                new MysqlBillingStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                Resolve::get($c, AccountCredit::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
                is_string($terms) ? $terms : '',
            ));
        });
        // Domain lock and transfer out (THREAT-MODEL-PROVISIONING.md §4.33): requests are queued here; the provider worker sends them and emails the code.
        $container->singleton(DomainContactsController::class, static function (Container $c): DomainContactsController {
            $env = Resolve::get($c, Configuration::class)->get('app.env');

            $vault = ContactVault::fromProcessEnvironment(Resolve::get($c, Logger::class));

            return new DomainContactsController(new DomainContacts(
                new MysqlDomainContactStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class), $vault),
                Resolve::get($c, AccountRoles::class),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                // PV-328, PV-333, OS-1: confirmed calls only, and only while the registrar's contact switch is on. PV-391: none without a key to store the contact.
                $vault->isOpen() ? self::switchedOn($c, OperatingSwitch::ContactChanges, DomainContacts::availableIn(is_string($env) ? $env : '')) : [],
                Resolve::get($c, SignInAlerts::class),
                // PV-323, T-70: held for 48 hours after the owner's address changed; PV-345, T-81: or after a support-led two-step recovery.
                new MysqlEmailChangeStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new MysqlMfaResetStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                // PV-387, PV-388: the account owner and the domain's contacts are told.
                new MysqlAccountOwners(Resolve::get($c, Repository::class)),
                new RegistrantNotices(Resolve::get($c, EmailOutbox::class), Resolve::get($c, Logger::class)),
            ), Resolve::get($c, Sessions::class), Resolve::get($c, MfaSettings::class));
        });
        // THREAT-MODEL-EXISTING-DOMAINS.md ED-10: leaves the claim for the provider worker, which alone knows what we hold.
        $container->singleton(ExistingDomainClaimsController::class, static fn (Container $c): ExistingDomainClaimsController => new ExistingDomainClaimsController(new ExistingDomainClaims(
            new MysqlDomainClaimStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new Argon2idPasswordHasher(),
            Resolve::get($c, AuditTrail::class),
            new SystemClock(),
        ), Resolve::get($c, Sessions::class)));
        $container->singleton(DomainTransferOutController::class, static function (Container $c): DomainTransferOutController {
            $env = Resolve::get($c, Configuration::class)->get('app.env');
            $domains = new MysqlDomainPrivacyStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class));

            return new DomainTransferOutController(new DomainTransferOut(
                new MysqlDomainLocks(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class), $domains),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                self::switchedOn($c, OperatingSwitch::TransfersOut, DomainTransferOut::availableIn(is_string($env) ? $env : '')),
                Resolve::get($c, SignInAlerts::class),
                // THREAT-MODEL-IDENTITY §6.34, T-70: held for 48 hours after the owner's address changed; PV-345, T-81: or after a support-led two-step recovery.
                new MysqlEmailChangeStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new MysqlMfaResetStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            ), Resolve::get($c, Sessions::class), Resolve::get($c, MfaSettings::class));
        });
        // DNS records (domain management DM-1, DM-2): edits are queued here and sent by the provider worker.
        $container->singleton(DnsController::class, static function (Container $c): DnsController {
            $domains = new MysqlDomainPrivacyStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class));

            $outside = new MysqlOutsideDomainStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class));

            return new DnsController(new DomainDns(
                new MysqlDnsZoneStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class), $domains, $outside),
                $domains,
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                new MysqlHostingReadingStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                $outside,
            ), Resolve::get($c, Sessions::class));
        });
        // Domains registered elsewhere (provisioning §4.51): the web tier reads our database only; the provider worker reads DNS.
        $container->singleton(OutsideDomainsController::class, static function (Container $c): OutsideDomainsController {
            [$connection, $repository] = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)];
            $configuration = Resolve::get($c, Configuration::class);
            $reserved = $configuration->get('app.hosting_reserved_domains');
            $env = $configuration->get('app.env');

            return new OutsideDomainsController(new OutsideDomains(
                new MysqlOutsideDomainStore($connection, $repository, Resolve::get($c, TransactionManager::class)),
                new OutsideDnsAccess(new MysqlHostingSalesStore($connection, $repository)),
                Resolve::get($c, ExtensionQuotes::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                array_values(array_filter(is_array($reserved) ? $reserved : [], is_string(...))),
                $env !== 'production',
                self::switchedOn($c, OperatingSwitch::TransfersIn, DomainTransferIn::transferableIn(is_string($env) ? $env : '')) !== [],
            ), Resolve::get($c, Sessions::class));
        });
        // Invoice and credit note PDFs (payments PD-1 to PD-9): one service for the customer and staff downloads.
        $container->singleton(InvoicePdfs::class, static function (Container $c): InvoicePdfs {
            return new InvoicePdfs(
                new MysqlInvoiceDocumentStore(Resolve::get($c, Repository::class)),
                new MysqlSellerDetailsStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, StaffAuthorizer::class),
                Resolve::get($c, AuditTrail::class),
            );
        });
        $container->singleton(DocumentsController::class, static fn (Container $c): DocumentsController => new DocumentsController(
            Resolve::get($c, InvoicePdfs::class),
            Resolve::get($c, Sessions::class),
        ));
        // Paying invoices (payments PY-5, PY-6, PY-17): the web tier records attempts; the payments worker starts checkouts.
        // Topping up account credit (payments §18).
        $container->singleton(CreditTopUpController::class, static function (Container $c): CreditTopUpController {
            $env = Resolve::get($c, Configuration::class)->get('app.env');
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $transactions = Resolve::get($c, TransactionManager::class);

            return new CreditTopUpController(new CreditTopUps(
                new MysqlCreditTopUpStore($connection, $repository, $transactions),
                new MysqlPaymentAttemptStore($connection, $repository, $transactions, Resolve::get($c, MysqlLedger::class)),
                new MysqlBillingStore($connection, $repository),
                new MysqlPaymentFeeSettingsStore($connection, $repository),
                Resolve::get($c, SwitchReader::class),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
                ProviderConnection::environmentFor(is_string($env) ? $env : ''),
                new TopUpLimitAlert(
                    Resolve::get($c, StaffDirectory::class),
                    Resolve::get($c, EmailOutbox::class),
                    new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                    Resolve::get($c, Logger::class),
                ),
            ), Resolve::get($c, Sessions::class));
        });
        // Bank transfer accounts (payments §21): the web tier records the request; the payments worker asks Paystack.
        $container->singleton(BankTransferController::class, static function (Container $c): BankTransferController {
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $transactions = Resolve::get($c, TransactionManager::class);

            return new BankTransferController(new BankTransferAccounts(
                new MysqlBankTransferStore($connection, $repository, $transactions, Resolve::get($c, MysqlLedger::class)),
                new MysqlBillingStore($connection, $repository),
                Resolve::get($c, SwitchReader::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
            ), Resolve::get($c, Sessions::class));
        });
        $container->singleton(PaymentsController::class, static function (Container $c): PaymentsController {
            $env = Resolve::get($c, Configuration::class)->get('app.env');

            return new PaymentsController(new InvoicePayments(
                new MysqlPaymentAttemptStore(
                    Resolve::get($c, Connection::class),
                    Resolve::get($c, Repository::class),
                    Resolve::get($c, TransactionManager::class),
                    Resolve::get($c, MysqlLedger::class),
                ),
                new MysqlBillingStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
                ProviderConnection::environmentFor(is_string($env) ? $env : ''),
                new MysqlPaymentFeeSettingsStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new MysqlAccountCredit(
                    Resolve::get($c, Connection::class),
                    Resolve::get($c, Repository::class),
                    Resolve::get($c, TransactionManager::class),
                    Resolve::get($c, MysqlLedger::class),
                ),
            ), Resolve::get($c, Sessions::class));
        });
        // Gateway webhooks (payments PY-3, PY-7): built only in payments-web, which holds the webhook ring and no gateway key (WK-2).
        $container->singleton(WebhookController::class, static function (Container $c): WebhookController {
            $ring = KeyRing::fromNamedProcessEnvironment('PAYMENTS_WEBHOOK_KEYS', 'PAYMENTS_WEBHOOK_ACTIVE_KEY', '(payments-web and payments worker only)')
                ?? throw new \InvalidArgumentException('PAYMENTS_WEBHOOK_KEYS and PAYMENTS_WEBHOOK_ACTIVE_KEY must be set.');
            $env = Resolve::get($c, Configuration::class)->get('app.env');
            $env = is_string($env) ? $env : '';
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);

            return new WebhookController(new WebhookReceiver(
                new SignedGatewayWebhooks(
                    new MysqlProviderCredentialStore($connection, $repository, new SecretCipher($ring), CredentialTable::WebhookSecrets),
                    ProviderConnection::environmentFor($env),
                    new SystemClock(),
                ),
                new MysqlGatewayEventStore($connection, Resolve::get($c, TransactionManager::class), $repository),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
                Resolve::get($c, Logger::class),
                new MysqlWebhookStatusStore($connection, $repository),
            ));
        });
        // Public price list (DS-11): selling prices only, cacheable.
        $container->singleton(DomainPricesController::class, static fn (Container $c): DomainPricesController => new DomainPricesController(new DomainPriceList(
            Resolve::get($c, ExtensionQuotes::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
        )));
        $container->singleton(FxRateStore::class, static fn (Container $c): FxRateStore => new MysqlFxRateStore(
            Resolve::get($c, Connection::class),
            Resolve::get($c, Repository::class),
            Resolve::get($c, TransactionManager::class),
        ));
        // Only the worker fetches rates (CD-16); the web tier never calls the rate source.
        $container->singleton(FxRateUpdater::class, static fn (Container $c): FxRateUpdater => new FxRateUpdater(
            new ExchangeRateApiSource((new RedisServiceCallLog(static fn (): RedisClient => Resolve::get($c, RedisClient::class)))->watch(
                new ProviderHttpClient([ExchangeRateApiSource::endpoint()], connectTimeoutMs: 3_000, totalTimeoutMs: 10_000, maxResponseBytes: 262_144),
                [[ExchangeRateApiSource::endpoint(), MonitoredService::ExchangeRates]],
            )),
            Resolve::get($c, FxRateStore::class),
            FxRatePolicy::defaults(),
            new SystemClock(),
            Resolve::get($c, Logger::class),
        ));
    }

    /** The RDAP pre-check (DS-2, DS-3), shared by the web search and the provider worker. */
    public static function rdapAvailability(RedisClient $redis): RdapAvailability
    {
        return new RdapAvailability(
            self::rdapDirectory($redis),
            new RdapLookup(),
            $redis,
            new RedisRateLimiter($redis),
            self::privateExtensions($redis),
        );
    }

    /** DS-33: which multi-label extensions the parent registry cannot answer for. */
    public static function privateExtensions(RedisClient $redis): PrivateExtensions
    {
        return new PrivateExtensions(self::rdapDirectory($redis), new RdapLookup(), $redis, new RedisRateLimiter($redis));
    }

    /**
     * A fresh quote engine. It loads prices once and keeps them, so a
     * long-running worker builds a new one each time instead of the singleton.
     */
    public static function extensionQuotes(Container $c): ExtensionQuotes
    {
        $repository = Resolve::get($c, Repository::class);

        return new ExtensionQuotes(
            [
                DomainNameApiClient::PROVIDER => getenv('DOMAINNAMEAPI_ENVIRONMENT') === 'ote' ? 'ote' : 'live',
                NamecheapClient::PROVIDER => getenv('NAMECHEAP_ENVIRONMENT') === 'sandbox' ? 'sandbox' : 'live',
                DynadotClient::PROVIDER => getenv('DYNADOT_ENVIRONMENT') === 'sandbox' ? 'sandbox' : 'live',
                // GO-12: go54 bills in NGN; its costs compare in USD with the accepted rate set.
                Go54Client::PROVIDER => Go54Client::ENVIRONMENT,
                // SP-10: the Spaceship price list has no sandbox.
                SpaceshipClient::PROVIDER => SpaceshipClient::ENVIRONMENT,
            ],
            new MysqlDomainCostStore(Resolve::get($c, Connection::class), $repository, Resolve::get($c, TransactionManager::class)),
            new MysqlExtensionSettingsStore(Resolve::get($c, Connection::class), $repository),
            Resolve::get($c, FxRateStore::class),
            new SystemClock(),
            Resolve::get($c, OrderLevels::class),
        );
    }

    /** Which RDAP server answers for an extension: IANA's bootstrap file, cached in Redis (DS-2). */
    public static function rdapDirectory(RedisClient $redis): CachedRdapDirectory
    {
        return new CachedRdapDirectory($redis, new RdapBootstrap(RedisServiceCallLog::on($redis)->watch(
            new ProviderHttpClient([RdapBootstrap::endpoint()], connectTimeoutMs: 3_000, totalTimeoutMs: 8_000, maxResponseBytes: RdapBootstrap::MAX_BYTES),
            [[RdapBootstrap::endpoint(), MonitoredService::RdapDirectory]],
        )));
    }

    public function boot(Application $application): void
    {
    }

    /**
     * THREAT-MODEL-OPERATING-SWITCHES OS-3: a registrar is offered to customers only while its switch is on.
     * Entries are a registrar key, or "registrar:real|simulated" for the lock list; unreadable switches are off (OS-5).
     *
     * @param list<string> $built
     * @return list<string>
     */
    private static function switchedOn(Container $c, OperatingSwitch $switch, array $built): array
    {
        $switches = Resolve::get($c, SwitchReader::class);

        return array_values(array_filter($built, static fn (string $entry): bool => $switches->isOn($switch, explode(':', $entry, 2)[0])));
    }
}
