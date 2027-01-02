<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Providers;

use PaxofiCloud\Application\Domains\Dns\Cleanup\DnsZoneCleanup;
use PaxofiCloud\Application\Domains\Dns\Cleanup\LeftoverZones;
use PaxofiCloud\Application\Domains\Dns\Cleanup\PaxofiHosts;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainClaimWorker;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainLinker;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainMatcher;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainReads;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainSync;
use PaxofiCloud\Application\Domains\Existing\OwnerEmailHash;
use PaxofiCloud\Application\Domains\Existing\RenewalGuard;
use PaxofiCloud\Application\Hosting\HostingCreditRenewalRun;
use PaxofiCloud\Application\Hosting\HostingDeletionGuard;
use PaxofiCloud\Application\Hosting\HostingDeletionRun;
use PaxofiCloud\Application\Hosting\HostingRenewalInvoices;
use PaxofiCloud\Application\Hosting\HostingTokenReminders;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\OrderLevels;
use PaxofiCloud\Application\Providers\CredentialReviewReminders;
use PaxofiCloud\Application\Provisioning\ProvisioningCustomerNotices;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAssignmentStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainClaimStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainMatchStore;
use PaxofiCloud\Infrastructure\Domains\MysqlExistingDomainStore;
use PaxofiCloud\Infrastructure\Domains\MysqlRenewalGuardStore;
use PaxofiCloud\Infrastructure\Domains\MysqlSharedEmailStore;
use PaxofiCloud\Infrastructure\Domains\MysqlZoneCleanupStore;
use PaxofiCloud\Application\Contracts\HostingAccounts;
use PaxofiCloud\Application\Contracts\HostingDomainProofReader;
use PaxofiCloud\Application\Hosting\CircuitBreakingHostingAccounts;
use PaxofiCloud\Application\Hosting\HostingAccountReadings;
use PaxofiCloud\Application\Hosting\HostingChangeHandler;
use PaxofiCloud\Application\Hosting\HostingCreateHandler;
use PaxofiCloud\Application\Hosting\HostingDomainLinker;
use PaxofiCloud\Application\Hosting\HostingDomainProofWorker;
use PaxofiCloud\Application\Hosting\HostingOpenWorker;
use PaxofiCloud\Application\Hosting\HostingPackageSwitch;
use PaxofiCloud\Application\Hosting\HostingPlanChangeWorker;
use PaxofiCloud\Application\Hosting\HostingRenewalRun;
use PaxofiCloud\Application\Hosting\HostingRenewHandler;
use PaxofiCloud\Application\Hosting\HostingServerReadings;
use PaxofiCloud\Application\Hosting\HostingSuspender;
use PaxofiCloud\Application\Hosting\HostingSuspensionRun;
use PaxofiCloud\Application\Hosting\HostingWriteGuard;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingClosureStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingCreditRenewalStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingDeletionStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingDomainStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingOpeningStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingPlanChangeStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingPlanStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingRenewalStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingLinkStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingReadingStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingServerStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingServiceStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingSuspensionStore;
use PaxofiCloud\Infrastructure\Hosting\SimulatedHostingAccounts;
use PaxofiCloud\Infrastructure\Hosting\SimulatedHostingRemovals;
use PaxofiCloud\Infrastructure\Hosting\SimulatedSiteProbe;
use PaxofiCloud\Infrastructure\Hosting\SodiumHostingLinks;
use PaxofiCloud\Infrastructure\Identity\Argon2idPasswordHasher;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningNoticeStore;
use PaxofiCloud\Integration\Dns\Simulated\SimulatedRegistryNameServers;
use PaxofiCloud\Integration\Hosting\Dns\PublicDnsProofReader;
use PaxofiCloud\Integration\Hosting\PublicSiteProbe;
use PaxofiCloud\Integration\Hosting\Simulated\SimulatedDomainProofs;
use PaxofiCloud\Integration\Hosting\Simulated\SimulatedHostingServers;
use PaxofiCloud\Integration\Hosting\Whm\WhmClient;
use PaxofiCloud\Integration\Hosting\Whm\WhmHostingAccounts;
use PaxofiCloud\Integration\Hosting\Whm\WhmHostingRemovals;
use PaxofiCloud\Integration\Hosting\Whm\WhmRemovalClient;
use PaxofiCloud\Integration\Hosting\Whm\WhmServerReader;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Integration\Rdap\RdapNameServers;
use PaxofiCloud\Infrastructure\Domains\MysqlVerificationReminderStore;
use PaxofiCloud\Application\Domains\Verification\RegistrantVerificationReminders;
use PaxofiCloud\Application\Domains\Contacts\CircuitBreakingContactChanger;
use PaxofiCloud\Application\Domains\Contacts\DomainContactChanger;
use PaxofiCloud\Application\Domains\Contacts\DomainContacts;
use PaxofiCloud\Application\Domains\Contacts\DomainContactWorker;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerChanger;
use PaxofiCloud\Application\Domains\Expiry\DomainExpiryReminders;
use PaxofiCloud\Infrastructure\Billing\MysqlBillingStore;
use PaxofiCloud\Infrastructure\Billing\MysqlTaxRateStore;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewal;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenewWorker;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenewStore;
use PaxofiCloud\Application\Contracts\AccountCredit;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServerWorker;
use PaxofiCloud\Application\Domains\TransferOut\CircuitBreakingLocker;
use PaxofiCloud\Application\Domains\TransferOut\DomainLocker;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Operations\Switches\SwitchedRegistrars;
use PaxofiCloud\Application\Domains\TransferOut\DomainLockWorker;
use PaxofiCloud\Application\Domains\TransferOut\DomainTransferOut;
use PaxofiCloud\Application\Domains\Sync\DomainReader;
use PaxofiCloud\Application\Domains\Sync\DomainSync;
use PaxofiCloud\Application\Domains\Sync\SyncDomain;
use PaxofiCloud\Application\Domains\TransferOut\TransferOutWatch;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainLocks;
use PaxofiCloud\Application\Domains\Dns\DnsChangeWorker;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainWorker;
use PaxofiCloud\Infrastructure\Domains\MysqlOutsideDomainStore;
use PaxofiCloud\Integration\Dns\Simulated\SimulatedPublicNameServers;
use PaxofiCloud\Integration\Hosting\Dns\PublicNameServerReader;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyChanger;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyWorker;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainContactStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainNameServerStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDnsZoneStore;
use PaxofiCloud\Integration\Dns\Simulated\SimulatedDnsZones;
use PaxofiCloud\Integration\Dns\PowerDns\PowerDnsZones;
use PaxofiCloud\Application\Domains\Dns\DnsWriteGuard;
use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainExpiryReminderStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Integration\Rdap\RdapBootstrap;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiDomainList;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiRenewalSetting;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapDomainList;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedDomainList;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedRenewalSetting;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipRenewalSetting;
use PaxofiCloud\Integration\Security\PwnedPasswordsRangeCheck;
use PaxofiCloud\Integration\Security\TurnstileVerification;
use PaxofiCloud\Integration\Fx\ExchangeRateApiSource;
use PaxofiCloud\Integration\Email\PostmarkEmailSender;
use PaxofiCloud\Integration\Email\ResendEmailSender;
use PaxofiCloud\Integration\Email\BrevoEmailSender;
use PaxofiCloud\Integration\Payments\Flutterwave\FlutterwaveClient;
use PaxofiCloud\Integration\Payments\Paystack\PaystackClient;
use PaxofiCloud\Integration\Provider\Http\ProviderEndpoint;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TlsReachability;
use PaxofiCloud\Application\Monitoring\ServiceCheckWorker;
use PaxofiCloud\Application\Monitoring\ServiceDownAlerts;
use PaxofiCloud\Infrastructure\Monitoring\RedisServiceCallLog;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Application\Monitoring\NameServerChecks;
use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Infrastructure\Extensions\MysqlExtensionSettingsStore;
use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Domains\CheckoutNameCheck;
use PaxofiCloud\Application\Domains\RegistrarCheckHealth;
use PaxofiCloud\Application\Domains\DomainLookupTestWorker;
use PaxofiCloud\Application\Domains\LookupHealth;
use PaxofiCloud\Application\Domains\LookupProbe;
use PaxofiCloud\Application\Domains\LookupSelfTest;
use PaxofiCloud\Application\Domains\RegistrarCheckWorker;
use PaxofiCloud\Application\Domains\RoutedAvailabilityChecker;
use PaxofiCloud\Integration\Registrar\Go54\Go54Availability;
use PaxofiCloud\Application\Domains\WhoisAvailability;
use PaxofiCloud\Application\Domains\WhoisServerDirectory;
use PaxofiCloud\Infrastructure\RateLimit\RedisRateLimiter;
use PaxofiCloud\Integration\Dns\SystemDnsProbe;
use PaxofiCloud\Integration\Dns\NameServerAddresses;
use PaxofiCloud\Integration\Dns\UdpNameServerProbe;
use PaxofiCloud\Integration\Whois\WhoisClient;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainSearchSettingsStore;
use Paxofi\Core\Application;
use Paxofi\Core\CLI\CommandRegistry;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Configuration;
use PaxofiCloud\Application\Contracts\CatalogueStore;
use Paxofi\Core\Contracts\Container;
use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\Provider;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Bootstrap\AppPaths;
use PaxofiCloud\Cli\AuditPurgeContextCommand;
use PaxofiCloud\Cli\AuditVerifyCommand;
use PaxofiCloud\Cli\LedgerVerifyCommand;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Cli\StaffBootstrapCommand;
use PaxofiCloud\Cli\StaffResetSignInCommand;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitations;
use PaxofiCloud\Application\Staff\Session\StaffSessions;
use PaxofiCloud\Application\Staff\Setup\StaffSignInReset;
use PaxofiCloud\Cli\Console;
use PaxofiCloud\Cli\DbGrantsCommand;
use PaxofiCloud\Cli\FxStatusCommand;
use PaxofiCloud\Cli\FxUpdateCommand;
use PaxofiCloud\Cli\PaymentsWorkCommand;
use PaxofiCloud\Application\Payments\CheckoutStarter;
use PaxofiCloud\Application\Payments\InvoiceExpiry;
use PaxofiCloud\Application\Payments\PaymentNotices;
use PaxofiCloud\Application\Payments\Transfers\BankTransferReceipts;
use PaxofiCloud\Application\Payments\Transfers\BankTransferWork;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountIssuer;
use PaxofiCloud\Application\Payments\Transfers\TransferAlerts;
use PaxofiCloud\Application\Payments\PaymentVerifier;
use PaxofiCloud\Application\Payments\OrderCompensations;
use PaxofiCloud\Application\Payments\RefundCustomerNotice;
use PaxofiCloud\Application\Payments\RefundPayouts;
use PaxofiCloud\Application\Payments\ExternalRefunds;
use PaxofiCloud\Infrastructure\Payments\MysqlExternalRefundStore;
use PaxofiCloud\Application\Payments\RefundStaffNotices;
use PaxofiCloud\Infrastructure\Payments\MysqlRefundStore;
use PaxofiCloud\Infrastructure\Payments\MysqlInvoiceExpiryStore;
use PaxofiCloud\Domain\Payments\GatewayMode;
use PaxofiCloud\Infrastructure\Payments\ConfiguredPaymentGateways;
use PaxofiCloud\Infrastructure\Payments\WebhookSecretCopies;
use PaxofiCloud\Infrastructure\Payments\MysqlBankTransferStore;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentAttemptStore;
use PaxofiCloud\Cli\ProvidersWorkCommand;
use PaxofiCloud\Application\Provisioning\FulfilmentStarter;
use PaxofiCloud\Application\Provisioning\ProvisioningWorker;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Application\Provisioning\Registration\CircuitBreakingRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\FailoverRules;
use PaxofiCloud\Application\Provisioning\Registration\RegistrarFailover;
use PaxofiCloud\Application\Provisioning\Renewal\CircuitBreakingRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewHandler;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegisterHandler;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\RegistrarCircuit;
use PaxofiCloud\Application\Provisioning\Registration\NameServers;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainSyncStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlRegistrationStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlRenewalStore;
use PaxofiCloud\Application\Domains\TransferIn\DomainTransferIn;
use PaxofiCloud\Application\Provisioning\TransferIn\CircuitBreakingTransferrer;
use PaxofiCloud\Application\Provisioning\TransferIn\DomainTransferInHandler;
use PaxofiCloud\Application\Provisioning\TransferIn\DomainTransferrer;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferCodePurge;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainTransfersIn;
use PaxofiCloud\Infrastructure\Secrets\SealedTransferCodes;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiRegistrar;
use PaxofiCloud\Integration\Registrar\Go54\Go54Registrar;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedAvailability;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedCheckoutOutage;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedRegistrar;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningJobStore;
use PaxofiCloud\Application\Registrar\DomainCostSync;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Application\Staff\FounderBootstrap;
use PaxofiCloud\Application\Staff\StaffManagerAlerts;
use PaxofiCloud\Cli\PricesStatusCommand;
use PaxofiCloud\Cli\PricesSyncCommand;
use PaxofiCloud\Domain\Registrar\CostQuarantinePolicy;
use PaxofiCloud\Infrastructure\Database\MysqlNamedLock;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PaxofiCloud\Infrastructure\Registrar\MysqlDomainCostStore;
use PaxofiCloud\Infrastructure\Registrar\MysqlProviderSyncRequests;
use PaxofiCloud\Integration\Provider\Http\ProviderHttpClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiEnvironment;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotAvailability;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotClient;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotEnvironment;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotRegistrar;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotSignature;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipAvailability;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipDomainList;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipRegistrar;
use PaxofiCloud\Application\Registrar\RegistrarApiCheck;
use PaxofiCloud\Integration\Registrar\Go54\Go54Client;
use PaxofiCloud\Infrastructure\Registrar\MysqlApiCheckStore;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapAvailability;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapClient;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapEnvironment;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapRegistrar;
use PaxofiCloud\Application\Audit\AuditContextRetention;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\StaffCredentialStore;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Reconciliation\DomainReconciliation;
use PaxofiCloud\Application\Reconciliation\HostingReconciliation;
use PaxofiCloud\Application\Reconciliation\NightlyRun;
use PaxofiCloud\Application\Reconciliation\PaymentReconciliation;
use PaxofiCloud\Application\Reconciliation\ReconciliationAlerts;
use PaxofiCloud\Infrastructure\Reconciliation\MysqlOurDomains;
use PaxofiCloud\Infrastructure\Reconciliation\MysqlOurHosting;
use PaxofiCloud\Infrastructure\Reconciliation\MysqlOurPayments;
use PaxofiCloud\Infrastructure\Reconciliation\MysqlReconciliationStore;
use PaxofiCloud\Infrastructure\Reconciliation\SimulatedAccountLister;
use PaxofiCloud\Integration\Hosting\Whm\WhmAccountLister;
use PaxofiCloud\Application\Support\SupportEmails;
use PaxofiCloud\Application\Support\SupportWatch;
use PaxofiCloud\Infrastructure\Support\MysqlStaffSupportStore;
use PaxofiCloud\Infrastructure\Support\MysqlSupportTicketStore;
use PaxofiCloud\Application\Contracts\StaffPasskeyStore;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Infrastructure\Secrets\CredentialIntakeWorker;
use PaxofiCloud\Infrastructure\Secrets\CredentialTable;
use PaxofiCloud\Infrastructure\Secrets\MysqlCredentialIntake;
use PaxofiCloud\Infrastructure\Secrets\SealedBox;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Application\Pricing\FxRateUpdater;
use PaxofiCloud\Cli\CredentialsListCommand;
use PaxofiCloud\Cli\CredentialsReencryptCommand;
use PaxofiCloud\Cli\CredentialsSetCommand;
use PaxofiCloud\Cli\CredentialStoreAccess;
use PaxofiCloud\Cli\MailKeygenCommand;
use PaxofiCloud\Cli\MailPurgeCommand;
use PaxofiCloud\Cli\MailStatusCommand;
use PaxofiCloud\Cli\MailWorkCommand;
use PaxofiCloud\Cli\MigrateCommand;
use PaxofiCloud\Cli\MigrateRollbackCheckCommand;
use PaxofiCloud\Cli\MigrateStatusCommand;
use PaxofiCloud\Infrastructure\Audit\MysqlAuditChain;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Database\RuntimeGrants;
use PaxofiCloud\Infrastructure\Email\EmailWorker;
use PaxofiCloud\Infrastructure\Email\MailWorkerFactory;
use PaxofiCloud\Infrastructure\Email\MysqlEmailRetention;
use PaxofiCloud\Infrastructure\Email\MysqlOutboxReport;
use PaxofiCloud\Application\Email\EmailRetention;
use PaxofiCloud\Infrastructure\Email\MysqlEmailDeliveryStats;
use PaxofiCloud\Application\Email\EmailDeliveryFailed;
use PaxofiCloud\Application\Email\DeliveryAlerts;
use PaxofiCloud\Infrastructure\Domains\ContactVault;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Secrets\InvalidKeyRing;
use PaxofiCloud\Infrastructure\Secrets\KeyRing;
use PaxofiCloud\Infrastructure\Secrets\MysqlProviderCredentialStatus;
use PaxofiCloud\Infrastructure\Secrets\MysqlProviderCredentialStore;
use PaxofiCloud\Infrastructure\Secrets\SecretCipher;
use PaxofiCloud\Infrastructure\Time\SystemClock;

final readonly class CliProvider implements Provider
{
    public function __construct(private Console $console)
    {
    }

    public function register(Application $application): void
    {
        $container = $application->container();
        $console = $this->console;

        $container->singleton(Migrator::class, static function (Container $c): Migrator {
            $repository = Resolve::get($c, Repository::class);

            return new Migrator(Resolve::get($c, Connection::class), $repository, new MysqlAdvisoryLock($repository));
        });

        $container->singleton(CommandRegistry::class, static function (Container $c) use ($console): CommandRegistry {
            // Service status SS-2: every worker records how its real calls to outside APIs end.
            $calls = new RedisServiceCallLog(static fn (): RedisClient => Resolve::get($c, RedisClient::class));
            $migrator = Resolve::get($c, Migrator::class);
            $directory = Resolve::get($c, AppPaths::class)->migrations();
            $loader = new MigrationLoader();

            // The key ring is read from the environment only when a credentials
            // command runs, so hosts without the keys can still migrate.
            $credentials = new CredentialStoreAccess(static fn (): MysqlProviderCredentialStore => new MysqlProviderCredentialStore(
                Resolve::get($c, Connection::class),
                Resolve::get($c, Repository::class),
                new SecretCipher(KeyRing::fromProcessEnvironment()),
            ));
            $clock = new SystemClock();

            $registry = new CommandRegistry();
            $registry->register(new MigrateCommand($migrator, $loader, $directory, $console));
            $registry->register(new MigrateStatusCommand($migrator, $loader, $directory, $console));
            $registry->register(new MigrateRollbackCheckCommand($migrator, $loader, $directory, $console));
            $registry->register(new DbGrantsCommand(new RuntimeGrants(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)), $console));
            $registry->register(new CredentialsSetCommand($credentials, $console, $clock));
            $registry->register(new CredentialsListCommand($credentials, $console, $clock));
            $registry->register(new CredentialsReencryptCommand($credentials, $console));
            $registry->register(new CredentialsReencryptCommand(new CredentialStoreAccess(static fn (): MysqlProviderCredentialStore => new MysqlProviderCredentialStore(
                Resolve::get($c, Connection::class),
                Resolve::get($c, Repository::class),
                new SecretCipher(KeyRing::fromNamedProcessEnvironment('PAYMENTS_CREDENTIAL_KEYS', 'PAYMENTS_CREDENTIAL_ACTIVE_KEY', '(payments worker only)')
                    ?? throw new InvalidKeyRing('PAYMENTS_CREDENTIAL_KEYS and PAYMENTS_CREDENTIAL_ACTIVE_KEY must be set (payments worker only).')),
                CredentialTable::PaymentGateways,
            )), $console, 'payments:reencrypt'));
            // Outbox retention (email E-16): built only when it runs, in the mail worker or by mail:purge.
            $retention = static fn (): EmailRetention => new EmailRetention(
                new MysqlEmailRetention(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                Resolve::get($c, AuditTrail::class),
                $clock,
                Resolve::get($c, Logger::class),
            );
            // Delivery alerts (email E-17): one instance per mail worker process, built when it runs.
            /** @var DeliveryAlerts|null $deliveryAlertsInstance */
            $deliveryAlertsInstance = null;
            $deliveryAlerts = static function () use ($c, $clock, $calls, &$deliveryAlertsInstance): DeliveryAlerts {
                return $deliveryAlertsInstance ??= new DeliveryAlerts(
                    new MysqlEmailDeliveryStats(Resolve::get($c, Repository::class)),
                    Resolve::get($c, RedisClient::class),
                    new StaffManagerAlerts(Resolve::get($c, StaffDirectory::class), Resolve::get($c, EmailOutbox::class), Resolve::get($c, Logger::class)),
                    Resolve::get($c, AuditTrail::class),
                    $clock,
                    Resolve::get($c, Logger::class),
                    // Brevo quota early warning (email E-18): only when BREVO_API_KEY is set.
                    MailWorkerFactory::brevoQuota(static fn (string $name): string|false => getenv($name), Resolve::get($c, Logger::class), $calls),
                );
            };
            // Audit request context purge (identity T-51, §6.14): daily in the mail worker, or by audit:purge-context.
            $auditChain = new MysqlAuditChain(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class));
            $auditContextRetention = static fn (): AuditContextRetention => new AuditContextRetention(
                $auditChain,
                Resolve::get($c, AuditTrail::class),
                $clock,
                Resolve::get($c, Logger::class),
            );
            // Support tickets past their target, and old ones (THREAT-MODEL-SUPPORT.md SU-8, SU-12).
            $support = static function () use ($c, $clock): SupportWatch {
                [$connection, $repository] = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)];
                $tickets = new MysqlSupportTicketStore($connection, $repository);

                return new SupportWatch(
                    $tickets,
                    new MysqlStaffSupportStore($connection, $repository),
                    new SupportEmails($tickets, Resolve::get($c, StaffDirectory::class), Resolve::get($c, EmailOutbox::class)),
                    Resolve::get($c, TransactionManager::class),
                    $clock,
                    Resolve::get($c, Logger::class),
                );
            };
            $registry->register(new MailWorkCommand(static fn (): EmailWorker => MailWorkerFactory::create(
                Resolve::get($c, Configuration::class),
                Resolve::get($c, Connection::class),
                Resolve::get($c, Repository::class),
                Resolve::get($c, Logger::class),
                onFailure: static function (EmailDeliveryFailed $failure) use ($deliveryAlerts): void {
                    $deliveryAlerts()->providerFailed($failure);
                },
                calls: $calls,
            ), $console, retention: $retention, alerts: $deliveryAlerts, auditContext: $auditContextRetention, support: $support));
            $registry->register(new MailPurgeCommand($retention, $console));
            $registry->register(new MailKeygenCommand($console));
            $registry->register(new MailStatusCommand(new MysqlOutboxReport(Resolve::get($c, Repository::class)), $console));
            $registry->register(new AuditVerifyCommand($auditChain, $console));
            $registry->register(new AuditPurgeContextCommand($auditContextRetention, $console));
            $registry->register(new LedgerVerifyCommand(new MysqlLedger(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)), $console));
            $registry->register(new FxUpdateCommand(static fn (): FxRateUpdater => Resolve::get($c, FxRateUpdater::class), $console));
            $registry->register(new FxStatusCommand(Resolve::get($c, FxRateStore::class), $console));
            $appEnv = Resolve::get($c, Configuration::class)->get('app.env');
            $appEnv = is_string($appEnv) ? $appEnv : '';
            $costStore = new MysqlDomainCostStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class));
            // Domain cost sync (THREAT-MODEL-DOMAIN-REGISTRAR.md, NC-9): built only when it runs, in the
            // provider worker, because it needs the KEK to open the registrar credential.
            $domainNameApi = static function (MysqlProviderCredentialStore $credentials, RegistrarWriteGuard $guard, int $totalTimeoutMs = 30_000) use ($calls, $appEnv): DomainNameApiClient {
                $gateway = DomainNameApiEnvironment::fromSetting((string) getenv('DOMAINNAMEAPI_ENVIRONMENT'), $appEnv);

                return new DomainNameApiClient(
                    $calls->watch(new ProviderHttpClient([DomainNameApiClient::endpoint($gateway)], connectTimeoutMs: 5_000, totalTimeoutMs: $totalTimeoutMs, maxResponseBytes: 1_048_576), [[DomainNameApiClient::endpoint($gateway), MonitoredService::DomainNameApi]]),
                    $credentials,
                    ProviderConnection::DomainNameApi->credentialId(ProviderConnection::environmentFor($appEnv)),
                    $gateway,
                    $guard,
                );
            };
            $syncFor = static function (string $provider) use ($calls, $c, $appEnv, $costStore, $domainNameApi): DomainCostSync {
                $audit = Resolve::get($c, AuditTrail::class);
                $logger = Resolve::get($c, Logger::class);
                $guard = new RegistrarWriteGuard(RegistrarWriteGuard::writesEnabled((string) getenv('REGISTRAR_WRITES'), $appEnv), $audit, Resolve::get($c, SwitchReader::class));
                $credentials = new MysqlProviderCredentialStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), new SecretCipher(KeyRing::fromProcessEnvironment()));
                $environment = ProviderConnection::environmentFor($appEnv);
                $feed = match ($provider) {
                    DomainNameApiClient::PROVIDER => $domainNameApi($credentials, $guard),
                    NamecheapClient::PROVIDER => (static function () use ($calls, $appEnv, $credentials, $environment, $guard): NamecheapClient {
                        $gateway = NamecheapEnvironment::fromSetting((string) getenv('NAMECHEAP_ENVIRONMENT'), $appEnv);

                        return new NamecheapClient(
                            // NC-5: the price sheet is large, so this endpoint alone gets a 16 MiB cap and a longer timeout.
                            $calls->watch(new ProviderHttpClient([NamecheapClient::endpoint($gateway)], connectTimeoutMs: 5_000, totalTimeoutMs: 60_000, maxResponseBytes: NamecheapClient::MAX_RESPONSE_BYTES), [[NamecheapClient::endpoint($gateway), MonitoredService::Namecheap]]),
                            $credentials,
                            ProviderConnection::Namecheap->credentialId($environment),
                            $gateway,
                            $guard,
                        );
                    })(),
                    DynadotClient::PROVIDER => (static function () use ($calls, $appEnv, $credentials, $environment, $guard): DynadotClient {
                        $gateway = DynadotEnvironment::fromSetting((string) getenv('DYNADOT_ENVIRONMENT'), $appEnv);

                        return new DynadotClient(
                            $calls->watch(new ProviderHttpClient([DynadotClient::endpoint($gateway)], connectTimeoutMs: 5_000, totalTimeoutMs: 30_000, maxResponseBytes: DynadotClient::MAX_RESPONSE_BYTES), [[DynadotClient::endpoint($gateway), MonitoredService::Dynadot]]),
                            $credentials,
                            ProviderConnection::Dynadot->credentialId($environment),
                            $gateway,
                            $guard,
                            static function (int $milliseconds): void {
                                usleep($milliseconds * 1000);
                            },
                            DynadotSignature::requestId(...),
                        );
                    })(),
                    // GO-11: go54's one price call; it has no test system, so the connection is the live one.
                    Go54Client::PROVIDER => new Go54Client(
                        $calls->watch(new ProviderHttpClient([Go54Client::endpoint()], connectTimeoutMs: 5_000, totalTimeoutMs: 30_000, maxResponseBytes: Go54Client::MAX_RESPONSE_BYTES), [[Go54Client::endpoint(), MonitoredService::Go54]]),
                        $credentials,
                        ProviderConnection::Go54->credentialId($environment),
                        $guard,
                        new SystemClock(),
                    ),
                    // SP-8 to SP-10: the Spaceship price list, paged under its rate limit; no sandbox.
                    SpaceshipClient::PROVIDER => new SpaceshipClient(
                        $calls->watch(new ProviderHttpClient([SpaceshipClient::endpoint()], connectTimeoutMs: 5_000, totalTimeoutMs: 30_000, maxResponseBytes: SpaceshipClient::MAX_RESPONSE_BYTES), [[SpaceshipClient::endpoint(), MonitoredService::Spaceship]]),
                        $credentials,
                        ProviderConnection::Spaceship->credentialId($environment),
                        $guard,
                    ),
                    default => throw new \InvalidArgumentException('Unknown price provider.'),
                };

                return new DomainCostSync(
                    $feed,
                    $costStore,
                    new MysqlNamedLock(Resolve::get($c, Repository::class)),
                    new CostQuarantinePolicy(),
                    new StaffManagerAlerts(Resolve::get($c, StaffDirectory::class), Resolve::get($c, EmailOutbox::class), $logger),
                    $audit,
                    new SystemClock(),
                    $logger,
                    static function (int $seconds): void {
                        sleep($seconds);
                    },
                    new MysqlProviderSyncRequests(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                );
            };
            // DomainNameAPI always runs (registrar #1); the others only once their connection has been
            // entered, so an unused registrar never raises "credential refused" alerts.
            $activeSyncs = static function () use ($c, $appEnv, $syncFor): array {
                $syncs = [$syncFor(DomainNameApiClient::PROVIDER)];
                $configured = (new MysqlProviderCredentialStatus(Resolve::get($c, Repository::class)))->configured();
                foreach ([ProviderConnection::Namecheap, ProviderConnection::Dynadot, ProviderConnection::Go54, ProviderConnection::Spaceship] as $connection) {
                    if (isset($configured[$connection->credentialId(ProviderConnection::environmentFor($appEnv))])) {
                        $syncs[] = $syncFor($connection->value);
                    }
                }

                return $syncs;
            };
            // Read-only registrar API checks (GO-10): built only in the provider worker, which can open the key,
            // and only for a registrar whose connection has been entered.
            $apiChecks = static function () use ($calls, $c, $appEnv): array {
                $connection = Resolve::get($c, Connection::class);
                $repository = Resolve::get($c, Repository::class);
                $credentialId = ProviderConnection::Go54->credentialId(ProviderConnection::environmentFor($appEnv));
                if (!isset((new MysqlProviderCredentialStatus($repository))->configured()[$credentialId])) {
                    return [];
                }
                $audit = Resolve::get($c, AuditTrail::class);

                return [new RegistrarApiCheck(
                    new Go54Client(
                        $calls->watch(new ProviderHttpClient([Go54Client::endpoint()], connectTimeoutMs: 5_000, totalTimeoutMs: 30_000, maxResponseBytes: Go54Client::MAX_RESPONSE_BYTES), [[Go54Client::endpoint(), MonitoredService::Go54]]),
                        new MysqlProviderCredentialStore($connection, $repository, new SecretCipher(KeyRing::fromProcessEnvironment())),
                        $credentialId,
                        new RegistrarWriteGuard(RegistrarWriteGuard::writesEnabled((string) getenv('REGISTRAR_WRITES'), $appEnv), $audit, Resolve::get($c, SwitchReader::class)),
                        new SystemClock(),
                    ),
                    new MysqlApiCheckStore($connection, $repository, Resolve::get($c, TransactionManager::class)),
                    new MysqlProviderSyncRequests($connection, $repository),
                    $audit,
                    new SystemClock(),
                    Resolve::get($c, Logger::class),
                )];
            };
            // Registrar availability check for customer search (DS-13): answered by the provider worker,
            // which can open the DomainNameAPI key; the web tier only queues names in Redis.
            // GO-16: each zone is checked by the registrar named in RoutedAvailabilityChecker::LOOKUP_VIA,
            // else by DomainNameAPI (today every zone, Nigerian ones included: go54 has no approved lookup).
            // go54's lookup stays wired but is asked only for zones the table gives it. Null while neither is connected. Worker only.
            $availabilityChecker = static function (int $totalTimeoutMs = 30_000) use ($calls, $c, $appEnv, $domainNameApi): ?AvailabilityChecker {
                $connection = Resolve::get($c, Connection::class);
                $repository = Resolve::get($c, Repository::class);
                $configured = (new MysqlProviderCredentialStatus($repository))->configured();
                $environment = ProviderConnection::environmentFor($appEnv);
                $hasDna = isset($configured[ProviderConnection::DomainNameApi->credentialId($environment)]);
                $hasGo54 = isset($configured[ProviderConnection::Go54->credentialId($environment)]);
                if (!$hasDna && !$hasGo54) {
                    return null;
                }
                $credentials = new MysqlProviderCredentialStore($connection, $repository, new SecretCipher(KeyRing::fromProcessEnvironment()));
                $guard = new RegistrarWriteGuard(RegistrarWriteGuard::writesEnabled((string) getenv('REGISTRAR_WRITES'), $appEnv), Resolve::get($c, AuditTrail::class), Resolve::get($c, SwitchReader::class));

                return new RoutedAvailabilityChecker(
                    $hasDna ? $domainNameApi($credentials, $guard, $totalTimeoutMs) : null,
                    $hasGo54 ? [Go54Client::PROVIDER => new Go54Availability(new Go54Client(
                        // GO-14 (4): inside the 14-second job budget.
                        $calls->watch(new ProviderHttpClient([Go54Client::endpoint()], connectTimeoutMs: 3_000, totalTimeoutMs: 10_000, maxResponseBytes: 262_144), [[Go54Client::endpoint(), MonitoredService::Go54]]),
                        $credentials,
                        ProviderConnection::Go54->credentialId($environment),
                        $guard,
                        new SystemClock(),
                    ))] : [],
                );
            };
            // CD-31: checkout's names, also while DomainNameAPI is down. Only connected registrars are backups. Worker only (PC-6).
            $checkoutNameCheck = static function () use ($calls, $c, $appEnv, $costStore, $availabilityChecker): CheckoutNameCheck {
                $connection = Resolve::get($c, Connection::class);
                $repository = Resolve::get($c, Repository::class);
                $redis = Resolve::get($c, RedisClient::class);
                $audit = Resolve::get($c, AuditTrail::class);
                $configured = (new MysqlProviderCredentialStatus($repository))->configured();
                $environment = ProviderConnection::environmentFor($appEnv);
                $connected = static fn (ProviderConnection $provider): bool => isset($configured[$provider->credentialId($environment)]);
                $credentials = new MysqlProviderCredentialStore($connection, $repository, new SecretCipher(KeyRing::fromProcessEnvironment()));
                $guard = new RegistrarWriteGuard(RegistrarWriteGuard::writesEnabled((string) getenv('REGISTRAR_WRITES'), $appEnv), $audit, Resolve::get($c, SwitchReader::class));
                $http = static fn (ProviderEndpoint $endpoint, MonitoredService $service, int $maxBytes): ProviderTransport => $calls->watch(
                    new ProviderHttpClient([$endpoint], connectTimeoutMs: 3_000, totalTimeoutMs: 5_000, maxResponseBytes: $maxBytes),
                    [[$endpoint, $service]],
                );
                $backups = [];
                if ($appEnv !== 'production') {
                    $backups = array_fill_keys([NamecheapClient::PROVIDER, DynadotClient::PROVIDER, SpaceshipClient::PROVIDER], new SimulatedAvailability(null, $appEnv, false));
                } else {
                    if ($connected(ProviderConnection::Namecheap)) {
                        $backups[NamecheapClient::PROVIDER] = new NamecheapAvailability(new NamecheapClient($http(NamecheapClient::endpoint(NamecheapEnvironment::Live), MonitoredService::Namecheap, 1_048_576), $credentials, ProviderConnection::Namecheap->credentialId($environment), NamecheapEnvironment::Live, $guard));
                    }
                    if ($connected(ProviderConnection::Dynadot)) {
                        $backups[DynadotClient::PROVIDER] = new DynadotAvailability(new DynadotClient(
                            $http(DynadotClient::endpoint(DynadotEnvironment::Live), MonitoredService::Dynadot, 1_048_576),
                            $credentials,
                            ProviderConnection::Dynadot->credentialId($environment),
                            DynadotEnvironment::Live,
                            $guard,
                            static function (int $milliseconds): void {
                                usleep($milliseconds * 1000);
                            },
                            DynadotSignature::requestId(...),
                        ));
                    }
                    if ($connected(ProviderConnection::Spaceship)) {
                        $backups[SpaceshipClient::PROVIDER] = new SpaceshipAvailability(new SpaceshipClient($http(SpaceshipClient::endpoint(), MonitoredService::Spaceship, SpaceshipClient::MAX_RESPONSE_BYTES), $credentials, ProviderConnection::Spaceship->credentialId($environment), $guard));
                    }
                }
                // CD-31 (3b): Nigerian names only, and the real lookup on staging too; go54 refuses it until it enables the action (GO-15).
                if ($connected(ProviderConnection::Go54)) {
                    $backups[Go54Client::PROVIDER] = new Go54Availability(new Go54Client($http(Go54Client::endpoint(), MonitoredService::Go54, 262_144), $credentials, ProviderConnection::Go54->credentialId($environment), $guard, new SystemClock()));
                }
                // CD-31 (2): 8 s, not the 30 s of other calls, so a hung registrar leaves time for a backup.
                $default = $availabilityChecker(8_000);
                $circuit = new RegistrarCircuit($redis, $audit, Resolve::get($c, Logger::class), self::provisioningAlerts($c));

                return new CheckoutNameCheck(
                    $appEnv === 'production' ? $default : new SimulatedCheckoutOutage($default, $appEnv),
                    $backups,
                    CommerceProvider::extensionQuotes($c),
                    new FailoverRules($circuit, $costStore, self::costEnvironments(), Resolve::get($c, FxRateStore::class), new SystemClock(), Resolve::get($c, OrderLevels::class)),
                    $circuit,
                    $redis,
                    new SystemClock(),
                    new SystemDnsProbe(),
                    CommerceProvider::rdapAvailability($redis),
                    self::whoisAvailability($c),
                    new MysqlDomainSearchSettingsStore($connection, $repository),
                    new RegistrarCheckHealth($redis),
                );
            };
            $registrarCheck = static function () use ($c, $availabilityChecker, $checkoutNameCheck): RegistrarCheckWorker {
                $connection = Resolve::get($c, Connection::class);
                $repository = Resolve::get($c, Repository::class);
                $redis = Resolve::get($c, RedisClient::class);

                return new RegistrarCheckWorker(
                    $redis,
                    $availabilityChecker,
                    new MysqlExtensionSettingsStore($connection, $repository),
                    Resolve::get($c, FxRateStore::class),
                    new RegistrarCheckHealth($redis),
                    new SystemClock(),
                    new SystemDnsProbe(),
                    self::whoisAvailability($c),
                    CommerceProvider::rdapAvailability($redis),
                    new MysqlDomainSearchSettingsStore($connection, $repository),
                    new LookupHealth($redis),
                    new RedisRateLimiter($redis),
                    $checkoutNameCheck,
                );
            };
            // Staff "Test a lookup" and the daily nic.<extension> self-test (DS-28, DS-31): every source, worker only.
            $lookupProbe = static fn (): LookupProbe => new LookupProbe(
                new SystemDnsProbe(),
                CommerceProvider::rdapAvailability(Resolve::get($c, RedisClient::class)),
                self::whoisAvailability($c),
            );
            $lookupTest = static fn (): DomainLookupTestWorker => new DomainLookupTestWorker(
                Resolve::get($c, RedisClient::class),
                $availabilityChecker,
                $lookupProbe(),
                new MysqlDomainSearchSettingsStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            );
            $selfTest = static fn (): LookupSelfTest => new LookupSelfTest(
                Resolve::get($c, RedisClient::class),
                static function () use ($c): array {
                    $quotes = CommerceProvider::extensionQuotes($c);

                    return array_values(array_filter($quotes->extensions(), static fn (string $tld): bool => $quotes->quote($tld) !== null));
                },
                $availabilityChecker,
                $lookupProbe(),
                new MysqlDomainSearchSettingsStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new SystemClock(),
            );
            $registry->register(new PricesSyncCommand($syncFor, $console));
            $costEnvironments = self::costEnvironments();
            $registry->register(new PricesStatusCommand($costStore, $console, $costEnvironments));
            // Domain registration (THREAT-MODEL-PROVISIONING.md §4.1). PV-16: outside production every
            // registrar that can register is simulated; production uses the real adapters behind DR-4.
            // PV-118: the same registrars, unwrapped, change privacy after registration; handed back through $privacyChangers.
            $registrationHandler = static function (?array &$privacyChangers = null, ?DomainRenewHandler &$renewHandler = null, ?DomainTransferInHandler &$transferHandler = null, ?array &$lockers = null, ?array &$contactChangers = null) use ($calls, $c, $appEnv, $costStore, $costEnvironments, $domainNameApi, $availabilityChecker): DomainRegisterHandler {
                $audit = Resolve::get($c, AuditTrail::class);
                if ($appEnv === 'production') {
                    $credentials = new MysqlProviderCredentialStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), new SecretCipher(KeyRing::fromProcessEnvironment()));
                    $guard = new RegistrarWriteGuard(RegistrarWriteGuard::writesEnabled((string) getenv('REGISTRAR_WRITES'), $appEnv), $audit, Resolve::get($c, SwitchReader::class));
                    // PV-77: registration gets its own client, with the normal 1 MiB cap (the 16 MiB cap is for the price sheet only).
                    $namecheap = new NamecheapClient(
                        $calls->watch(new ProviderHttpClient([NamecheapClient::endpoint(NamecheapEnvironment::Live)], connectTimeoutMs: 5_000, totalTimeoutMs: 60_000, maxResponseBytes: 1_048_576), [[NamecheapClient::endpoint(NamecheapEnvironment::Live), MonitoredService::Namecheap]]),
                        $credentials,
                        ProviderConnection::Namecheap->credentialId(ProviderConnection::environmentFor($appEnv)),
                        NamecheapEnvironment::Live,
                        $guard,
                    );
                    // PV-85, PV-92: the live Dynadot API, with its own client for the longer register call.
                    $dynadot = new DynadotClient(
                        $calls->watch(new ProviderHttpClient([DynadotClient::endpoint(DynadotEnvironment::Live)], connectTimeoutMs: 5_000, totalTimeoutMs: 60_000, maxResponseBytes: 1_048_576), [[DynadotClient::endpoint(DynadotEnvironment::Live), MonitoredService::Dynadot]]),
                        $credentials,
                        ProviderConnection::Dynadot->credentialId(ProviderConnection::environmentFor($appEnv)),
                        DynadotEnvironment::Live,
                        $guard,
                        static function (int $milliseconds): void {
                            usleep($milliseconds * 1000);
                        },
                        DynadotSignature::requestId(...),
                    );
                    // PV-93, PV-101: Spaceship registration with its own client for the longer register call.
                    $spaceship = new SpaceshipClient(
                        $calls->watch(new ProviderHttpClient([SpaceshipClient::endpoint()], connectTimeoutMs: 5_000, totalTimeoutMs: 60_000, maxResponseBytes: SpaceshipClient::MAX_RESPONSE_BYTES), [[SpaceshipClient::endpoint(), MonitoredService::Spaceship]]),
                        $credentials,
                        ProviderConnection::Spaceship->credentialId(ProviderConnection::environmentFor($appEnv)),
                        $guard,
                    );
                    $registrars = [
                        new DomainNameApiRegistrar($domainNameApi($credentials, $guard)),
                        new Go54Registrar(new Go54Client(
                            // A register call can take a while at the registry; reads keep the shorter limit.
                            $calls->watch(new ProviderHttpClient([Go54Client::endpoint()], connectTimeoutMs: 5_000, totalTimeoutMs: 60_000, maxResponseBytes: Go54Client::MAX_RESPONSE_BYTES), [[Go54Client::endpoint(), MonitoredService::Go54]]),
                            $credentials,
                            ProviderConnection::Go54->credentialId(ProviderConnection::environmentFor($appEnv)),
                            $guard,
                            new SystemClock(),
                        )),
                        new NamecheapRegistrar($namecheap),
                        new DynadotRegistrar($dynadot),
                        new SpaceshipRegistrar($spaceship),
                    ];
                    // PV-72: the same check customer search uses, asked once more just before buying.
                    $availability = $availabilityChecker();
                    // PV-378: after a failover the new registrar checks the name itself. go54 has no approved check (GO-16).
                    $ownChecks = [
                        NamecheapClient::PROVIDER => new NamecheapAvailability($namecheap),
                        DynadotClient::PROVIDER => new DynadotAvailability($dynadot),
                        SpaceshipClient::PROVIDER => new SpaceshipAvailability($spaceship),
                    ];
                } else {
                    $registrars = [
                        new SimulatedRegistrar(DomainNameApiClient::PROVIDER, $appEnv),
                        new SimulatedRegistrar(Go54Client::PROVIDER, $appEnv),
                        new SimulatedRegistrar(NamecheapClient::PROVIDER, $appEnv),
                        new SimulatedRegistrar(DynadotClient::PROVIDER, $appEnv),
                        new SimulatedRegistrar(SpaceshipClient::PROVIDER, $appEnv),
                    ];
                    // PV-76: the real check where connected, with the simulate-premium- and simulate-taken- names answered here.
                    $availability = new SimulatedAvailability($availabilityChecker(), $appEnv);
                    // PV-382: the own checks are simulated too.
                    $ownChecks = array_fill_keys([NamecheapClient::PROVIDER, DynadotClient::PROVIDER, SpaceshipClient::PROVIDER], new SimulatedAvailability(null, $appEnv, false));
                }

                $privacyChangers = $registrars;

                // PV-49: every registrar sits behind its circuit breaker, the staging simulator too.
                $circuit = new RegistrarCircuit(Resolve::get($c, RedisClient::class), $audit, Resolve::get($c, Logger::class), self::provisioningAlerts($c));
                // PV-144, PV-149, R-33: every registrar has a renew call (on staging, the simulator), behind the same breaker.
                // OS-3, OS-9: and behind each registrar's renewals switch.
                $switches = Resolve::get($c, SwitchReader::class);
                $renewers = array_map(static fn (DomainRenewer $registrar): DomainRenewer => SwitchedRegistrars::renewer(new CircuitBreakingRenewer($registrar, $circuit), $switches), $registrars);
                $renewHandler = new DomainRenewHandler(
                    new MysqlRenewalStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                    $renewers,
                    $costStore,
                    $costEnvironments,
                    Resolve::get($c, FxRateStore::class),
                    $audit,
                    new SystemClock(),
                );
                // PV-265, PV-268: transfers in, behind the same breaker, only at registrars with a transfer call here (on staging, the
                // simulator). The provider worker alone holds the intake secret key that opens the sealed codes (PV-261, PC-6).
                $transferrers = array_values(array_map(
                    static fn (DomainTransferrer $registrar): DomainTransferrer => SwitchedRegistrars::transferrer(new CircuitBreakingTransferrer($registrar, $circuit), $switches),
                    array_filter($registrars, static fn (mixed $r): bool => $r instanceof DomainTransferrer && in_array($r->provider(), DomainTransferIn::transferableIn($appEnv), true)),
                ));
                // PV-284: lock, code and transfer-out status only at registrars with those calls here (on staging, the simulator), behind the same breaker.
                $lockers = array_values(array_map(
                    static fn (DomainLocker $registrar): DomainLocker => SwitchedRegistrars::locker(new CircuitBreakingLocker($registrar, $circuit), $switches),
                    array_filter($registrars, static fn (mixed $r): bool => $r instanceof DomainLocker
                        && in_array(DomainTransferOut::key($r->provider(), $r->simulated()), DomainTransferOut::availableIn($appEnv), true)),
                ));
                // PV-325, PV-328: contact changes only at registrars with a confirmed call here (on staging, the simulator),
                // behind the same breaker and each registrar's contact switch (OS-1, PV-333).
                $contactChangers = array_values(array_map(
                    static fn (DomainContactChanger $registrar): DomainContactChanger => SwitchedRegistrars::contactChanger(new CircuitBreakingContactChanger($registrar, $circuit), $switches),
                    array_filter($registrars, static fn (mixed $r): bool => $r instanceof DomainContactChanger
                        && in_array(DomainContacts::key($r->provider(), $r->simulated()), DomainContacts::availableIn($appEnv), true)),
                ));
                $intakePublic = getenv('CREDENTIAL_INTAKE_PUBLIC_KEY');
                $intakeSecret = getenv('CREDENTIAL_INTAKE_SECRET_KEY');
                if ($transferrers !== [] && is_string($intakePublic) && $intakePublic !== '' && is_string($intakeSecret) && $intakeSecret !== '') {
                    $transferHandler = new DomainTransferInHandler(
                        new MysqlDomainTransfersIn(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                        $transferrers,
                        new SealedTransferCodes(SealedBox::forOpening($intakePublic, $intakeSecret)),
                        $costStore,
                        $costEnvironments,
                        Resolve::get($c, FxRateStore::class),
                        $audit,
                        new SystemClock(),
                    );
                }
                $registrars = array_map(static fn (DomainRegistrar $registrar): DomainRegistrar => new CircuitBreakingRegistrar($registrar, $circuit), $registrars);
                $registrationStore = new MysqlRegistrationStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class));
                $alerts = self::provisioningAlerts($c);

                return new DomainRegisterHandler(
                    $registrationStore,
                    $registrars,
                    $costStore,
                    $costEnvironments,
                    Resolve::get($c, FxRateStore::class),
                    NameServers::fromSetting((string) getenv('DOMAIN_DEFAULT_NAMESERVERS')),
                    $audit,
                    new SystemClock(),
                    $availability,
                    // OS-14, OS-17: a paused registrar's orders wait.
                    Resolve::get($c, OrderLevels::class),
                    // Domain management DM-1, ADR-003 rule 7: the zone is made on our DNS servers before a domain that uses them is bought.
                    // Production uses our PowerDNS primary (none until POWERDNS_API_URL is set, so such registrations wait for staff); staging the simulator.
                    $appEnv === 'production' ? self::powerDns($c, $appEnv) : [new SimulatedDnsZones($appEnv)],
                    // PV-288, R-15: the check before registration waits behind the same registrar breakers.
                    $circuit,
                    null,
                    // Section 4.37 (CEO decision, 20 Dec 2026): a registration leaves a registrar whose breaker is open.
                    new RegistrarFailover(
                        $registrationStore,
                        $circuit,
                        $costStore,
                        $costEnvironments,
                        Resolve::get($c, FxRateStore::class),
                        $audit,
                        new SystemClock(),
                        Resolve::get($c, OrderLevels::class),
                        static function (string $from, string $to) use ($alerts): void {
                            $alerts->registrarFailover($from, $to);
                        },
                    ),
                    $ownChecks,
                    self::leftoverZones($c),
                );
            };
            // Provider worker (PC-6): the only process with the intake secret key and the KEK.
            $registry->register(new ProvidersWorkCommand(static function () use ($c): CredentialIntakeWorker {
                $public = getenv('CREDENTIAL_INTAKE_PUBLIC_KEY');
                $secret = getenv('CREDENTIAL_INTAKE_SECRET_KEY');
                if (!is_string($public) || !is_string($secret) || $public === '' || $secret === '') {
                    throw new \InvalidArgumentException('CREDENTIAL_INTAKE_PUBLIC_KEY and CREDENTIAL_INTAKE_SECRET_KEY must be set.');
                }
                $env = Resolve::get($c, Configuration::class)->get('app.env');
                $connection = Resolve::get($c, Connection::class);
                $repository = Resolve::get($c, Repository::class);

                return new CredentialIntakeWorker(
                    ProviderConnection::environmentFor(is_string($env) ? $env : ''),
                    new MysqlCredentialIntake($connection, $repository, Resolve::get($c, TransactionManager::class)),
                    SealedBox::forOpening($public, $secret),
                    new MysqlProviderCredentialStore($connection, $repository, new SecretCipher(KeyRing::fromProcessEnvironment())),
                    Resolve::get($c, StaffDirectory::class),
                    Resolve::get($c, EmailOutbox::class),
                    Resolve::get($c, AuditTrail::class),
                    new SystemClock(),
                    Resolve::get($c, Logger::class),
                );
            }, $console, null, $activeSyncs, static fn (): FxRateUpdater => Resolve::get($c, FxRateUpdater::class), $registrarCheck, $lookupTest, $selfTest, $apiChecks, static fn (): FulfilmentStarter => new FulfilmentStarter(
                self::provisioningJobs($c),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                self::provisioningAlerts($c),
            ), static function () use ($c, $registrationHandler, $appEnv): ProvisioningWorker {
                $registrars = [];
                $renewHandler = null;
                $transferHandler = null;
                $lockers = [];
                $contactChangers = [];
                $handler = $registrationHandler($registrars, $renewHandler, $transferHandler, $lockers, $contactChangers);
                /** @var list<DomainContactChanger> $contactChangers */
                $contactChangers = array_values(array_filter(is_array($contactChangers) ? $contactChangers : [], static fn (mixed $r): bool => $r instanceof DomainContactChanger));
                /** @var list<DomainLocker> $lockers */
                $lockers = array_values(array_filter(is_array($lockers) ? $lockers : [], static fn (mixed $l): bool => $l instanceof DomainLocker));
                // PV-120: only the registrars whose privacy call is built.
                $changers = array_values(array_filter(is_array($registrars) ? $registrars : [], static fn (mixed $r): bool => $r instanceof DomainPrivacyChanger));
                // PV-171: only the registrars whose name server call is built.
                $nameServerChangers = array_values(array_filter(is_array($registrars) ? $registrars : [], static fn (mixed $r): bool => $r instanceof DomainNameServerChanger));
                // PV-302: every registrar reads its domains, unwrapped: the sync never counts against a breaker.
                $readers = array_values(array_filter(is_array($registrars) ? $registrars : [], static fn (mixed $r): bool => $r instanceof DomainReader));
                $alerts = self::provisioningAlerts($c);

                return new ProvisioningWorker(
                    self::provisioningJobs($c),
                    new SystemClock(),
                    [$handler, ...($renewHandler instanceof DomainRenewHandler ? [$renewHandler] : []), ...($transferHandler instanceof DomainTransferInHandler ? [$transferHandler] : []), ...self::hostingHandlers($c, $appEnv)],
                    alerts: $alerts,
                    logger: Resolve::get($c, Logger::class),
                    privacy: new DomainPrivacyWorker(
                        self::domainPrivacyStore($c),
                        new SystemClock(),
                        $changers,
                        Resolve::get($c, AuditTrail::class),
                        $alerts,
                        Resolve::get($c, Logger::class),
                    ),
                    nameServers: new DomainNameServerWorker(
                        new MysqlDomainNameServerStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class), self::domainPrivacyStore($c)),
                        new SystemClock(),
                        $nameServerChangers,
                        Resolve::get($c, AuditTrail::class),
                        $alerts,
                        Resolve::get($c, Logger::class),
                        // PV-398: the zone is on our DNS servers before a domain is sent to them.
                        $appEnv === 'production' ? self::powerDns($c, $appEnv) : [new SimulatedDnsZones($appEnv)],
                        self::leftoverZones($c),
                    ),
                    // PV-224: expiry reminder emails, at most every 15 minutes per worker.
                    reminders: new DomainExpiryReminders(
                        new MysqlDomainExpiryReminderStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                        Resolve::get($c, EmailOutbox::class),
                        new SystemClock(),
                        Resolve::get($c, Logger::class),
                    ),
                    // PV-237: auto-renew from account credit, at most once an hour per worker. It places and pays
                    // renewal orders only; the renew handler above renews them at the registrar like any paid order.
                    autoRenew: new DomainAutoRenewWorker(
                        Resolve::get($c, DomainAutoRenewStore::class),
                        Resolve::get($c, DomainRenewal::class),
                        Resolve::get($c, AccountCredit::class),
                        new MysqlBillingStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                        Resolve::get($c, EmailOutbox::class),
                        Resolve::get($c, AuditTrail::class),
                        new SystemClock(),
                        Resolve::get($c, Logger::class),
                    ),
                    // PV-262: sealed transfer codes of transfers that will never be sent are purged.
                    transferCodes: new TransferCodePurge(
                        new MysqlDomainTransfersIn(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                        new SystemClock(),
                        Resolve::get($c, Logger::class),
                    ),
                    // PV-277, PV-278: lock, unlock and transfer code requests; the code goes straight into the owner's sealed email.
                    locks: new DomainLockWorker(
                        self::domainLocks($c),
                        new SystemClock(),
                        $lockers,
                        Resolve::get($c, EmailOutbox::class),
                        Resolve::get($c, AuditTrail::class),
                        $alerts,
                        Resolve::get($c, Logger::class),
                    ),
                    // PV-280, PV-281: lock new domains, watch unlocked ones, re-lock after 7 days.
                    transferOut: new TransferOutWatch(
                        self::domainLocks($c),
                        new SystemClock(),
                        $lockers,
                        Resolve::get($c, EmailOutbox::class),
                        Resolve::get($c, AuditTrail::class),
                        Resolve::get($c, Logger::class),
                    ),
                    // Section 4.36: each domain read at its registrar once a day (on staging, the simulator). It only waits for
                    // the registrar breakers and never reports to them (PV-303).
                    sync: new DomainSync(
                        new MysqlDomainSyncStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                        $readers,
                        new RegistrarCircuit(Resolve::get($c, RedisClient::class), Resolve::get($c, AuditTrail::class), Resolve::get($c, Logger::class), $alerts),
                        Resolve::get($c, AuditTrail::class),
                        new SystemClock(),
                        static function (string $finding, SyncDomain $domain, ?\DateTimeImmutable $registryExpiry) use ($alerts): void {
                            $alerts->domainRegistryFinding($domain->id, $domain->name, $domain->registrar, $domain->expiresAt, $finding === 'gone' ? null : $registryExpiry);
                        },
                        static function (int $milliseconds): void {
                            usleep($milliseconds * 1000);
                        },
                        static fn (): float => hrtime(true) / 1e9,
                        Resolve::get($c, Logger::class),
                    ),
                    // PV-325: registrant contact changes; the contact is read from its own table, never the job row.
                    contacts: new DomainContactWorker(
                        new MysqlDomainContactStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class), ContactVault::fromProcessEnvironment(Resolve::get($c, Logger::class))),
                        new SystemClock(),
                        $contactChangers,
                        Resolve::get($c, AuditTrail::class),
                        $alerts,
                        Resolve::get($c, Logger::class),
                    ),
                    // PV-330: day 1 and day 7 reminders to confirm the registrant email; our records only, no registrar call.
                    verification: new RegistrantVerificationReminders(
                        new MysqlVerificationReminderStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class), ContactVault::fromProcessEnvironment(Resolve::get($c, Logger::class))),
                        Resolve::get($c, EmailOutbox::class),
                        new SystemClock(),
                        Resolve::get($c, Logger::class),
                    ),
                    // E-19: "your domain is registered" and "your hosting is ready".
                    customers: new ProvisioningCustomerNotices(
                        new MysqlProvisioningNoticeStore(Resolve::get($c, Repository::class)),
                        Resolve::get($c, EmailOutbox::class),
                        Resolve::get($c, Logger::class),
                    ),
                    // Section 4.41: a departed domain's zone leaves our DNS servers once the registry no longer
                    // sends the domain to them, or after 30 days; records naming an unused PaxofiCloud host are flagged.
                    zoneCleanup: new DnsZoneCleanup(
                        new MysqlZoneCleanupStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                        $appEnv === 'production' ? self::powerDns($c, $appEnv) : [new SimulatedDnsZones($appEnv)],
                        $appEnv === 'production' ? new RdapNameServers(CommerceProvider::rdapDirectory(Resolve::get($c, RedisClient::class))) : null,
                        $appEnv === 'production' ? null : new SimulatedRegistryNameServers(),
                        new PaxofiHosts(self::appHost()),
                        Resolve::get($c, AuditTrail::class),
                        new SystemClock(),
                        Resolve::get($c, Logger::class),
                    ),
                    // Domain management DM-1: DNS changes run here only. Staging sends them to the simulator;
                    // production sends them to our PowerDNS primary once its private API address is set (ADR-003).
                    dns: new DnsChangeWorker(
                        new MysqlDnsZoneStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class), self::domainPrivacyStore($c), self::outsideDomains($c)),
                        new SystemClock(),
                        $appEnv === 'production' ? self::powerDns($c, $appEnv) : [new SimulatedDnsZones($appEnv)],
                        Resolve::get($c, AuditTrail::class),
                        $alerts,
                        Resolve::get($c, Logger::class),
                        self::leftoverZones($c),
                    ),
                );
            }, static fn (): ServiceCheckWorker => new ServiceCheckWorker(
                Resolve::get($c, RedisClient::class),
                new TlsReachability(),
                new SystemClock(),
                self::serviceHosts($appEnv),
            ), static function () use ($c): ServiceDownAlerts {
                $redis = Resolve::get($c, RedisClient::class);

                return new ServiceDownAlerts(
                    new RedisServiceCallLog(static fn (): RedisClient => $redis),
                    Resolve::get($c, StaffDirectory::class),
                    Resolve::get($c, EmailOutbox::class),
                    $redis,
                    new RedisRateLimiter($redis),
                    Resolve::get($c, AuditTrail::class),
                    new SystemClock(),
                    Resolve::get($c, Logger::class),
                );
            }, static fn (): NameServerChecks => new NameServerChecks(
                new UdpNameServerProbe(),
                new RedisServiceCallLog(static fn (): RedisClient => Resolve::get($c, RedisClient::class)),
                new SystemClock(),
                NameServerAddresses::fromSetting((string) getenv('DNS_SERVER_ADDRESSES')),
            ), static fn (): HostingServerReadings => self::hostingServerReadings($c, $appEnv), static fn (): HostingDomainProofWorker => new HostingDomainProofWorker(
                new MysqlHostingDomainStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                self::domainProofs($appEnv),
                new SystemClock(),
            ), static fn (): HostingOpenWorker => new HostingOpenWorker(
                new MysqlHostingOpeningStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new MysqlHostingServiceStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                new MysqlHostingServerStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                self::hostingAccounts($c, $appEnv),
                new SodiumHostingLinks(),
                new SystemClock(),
            ), static fn (): HostingAccountReadings => new HostingAccountReadings(
                // HO-39: test sites look at their own records; production asks the internet and its own servers.
                new MysqlHostingReadingStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new MysqlHostingServerStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                self::hostingAccounts($c, $appEnv),
                $appEnv === 'production' ? new PublicSiteProbe() : new SimulatedSiteProbe(Resolve::get($c, Repository::class), new SystemClock(), $appEnv),
                self::hostingGuard($c, $appEnv),
                new SystemClock(),
            ), static fn (): HostingPlanChangeWorker => self::planChanges($c, $appEnv), static function () use ($c, $appEnv, $calls, $domainNameApi, $registrationHandler): ExistingDomainSync {
                $audit = Resolve::get($c, AuditTrail::class);
                // ED-22: all five registrars can read one domain, as the daily sync does (PV-302).
                $registrars = [];
                $registrationHandler($registrars);
                $readers = array_values(array_filter(is_array($registrars) ? $registrars : [], static fn (mixed $r): bool => $r instanceof DomainReader));
                if ($appEnv === 'production') {
                    $credentials = new MysqlProviderCredentialStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), new SecretCipher(KeyRing::fromProcessEnvironment()));
                    // ED-1: writes are off whatever the switches say; these clients only ever list and read.
                    $guard = new RegistrarWriteGuard(false, $audit);
                    $listers = [
                        new DomainNameApiDomainList($domainNameApi($credentials, $guard)),
                        new NamecheapDomainList(new NamecheapClient(
                            $calls->watch(new ProviderHttpClient([NamecheapClient::endpoint(NamecheapEnvironment::Live)], connectTimeoutMs: 5_000, totalTimeoutMs: 30_000, maxResponseBytes: 1_048_576), [[NamecheapClient::endpoint(NamecheapEnvironment::Live), MonitoredService::Namecheap]]),
                            $credentials,
                            ProviderConnection::Namecheap->credentialId(ProviderConnection::environmentFor($appEnv)),
                            NamecheapEnvironment::Live,
                            $guard,
                        )),
                        new SpaceshipDomainList(new SpaceshipClient(
                            $calls->watch(new ProviderHttpClient([SpaceshipClient::endpoint()], connectTimeoutMs: 5_000, totalTimeoutMs: 30_000, maxResponseBytes: 1_048_576), [[SpaceshipClient::endpoint(), MonitoredService::Spaceship]]),
                            $credentials,
                            ProviderConnection::Spaceship->credentialId(ProviderConnection::environmentFor($appEnv)),
                            $guard,
                        )),
                    ];
                    // ED-25: turning a registrar's own renewal off is a change, so the setting and the switch decide, as for every other change.
                    $writes = RegistrarWriteGuard::writesEnabled((string) getenv('REGISTRAR_WRITES'), $appEnv);
                    $switches = Resolve::get($c, SwitchReader::class);
                    $writer = new RegistrarWriteGuard($writes, $audit, $switches);
                    $settings = [
                        new DomainNameApiRenewalSetting($domainNameApi($credentials, $writer)),
                        new SpaceshipRenewalSetting(new SpaceshipClient(
                            $calls->watch(new ProviderHttpClient([SpaceshipClient::endpoint()], connectTimeoutMs: 5_000, totalTimeoutMs: 30_000, maxResponseBytes: 1_048_576), [[SpaceshipClient::endpoint(), MonitoredService::Spaceship]]),
                            $credentials,
                            ProviderConnection::Spaceship->credentialId(ProviderConnection::environmentFor($appEnv)),
                            $writer,
                        )),
                    ];
                    $writesOn = static fn (): bool => $writes && $switches->isOn(OperatingSwitch::RegistrarWrites);
                } else {
                    $settings = [new SimulatedRenewalSetting(DomainNameApiClient::PROVIDER, $appEnv), new SimulatedRenewalSetting(SpaceshipClient::PROVIDER, $appEnv)];
                    $writesOn = static fn (): bool => false;
                    $listers = [
                        new SimulatedDomainList(DomainNameApiClient::PROVIDER, new SystemClock(), $appEnv),
                        new SimulatedDomainList(NamecheapClient::PROVIDER, new SystemClock(), $appEnv),
                        new SimulatedDomainList(SpaceshipClient::PROVIDER, new SystemClock(), $appEnv),
                    ];
                }

                $circuit = new RegistrarCircuit(Resolve::get($c, RedisClient::class), $audit, Resolve::get($c, Logger::class));
                $db = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)];
                $clock = new SystemClock();
                $outbox = Resolve::get($c, EmailOutbox::class);
                $logger = Resolve::get($c, Logger::class);
                $shared = new MysqlSharedEmailStore($db[0], $db[1]);
                $reads = new ExistingDomainReads($readers, $listers, $circuit, $appEnv, $logger);
                // ED-3: derived from the worker's own key ring; a new active key makes every owner be read again.
                $ring = KeyRing::fromProcessEnvironment();
                $hash = new OwnerEmailHash($ring->activeKeyId, $ring->activeKey());

                return new ExistingDomainSync(
                    new MysqlExistingDomainStore(...$db),
                    $listers,
                    $circuit,
                    $audit,
                    $clock,
                    static function (int $milliseconds): void {
                        usleep($milliseconds * 1000);
                    },
                    $appEnv,
                    $logger,
                    [
                        // A customer is at the screen, then staff, then nobody.
                        new ExistingDomainClaimWorker(new MysqlDomainClaimStore(...$db), $shared, $reads, $hash, new Argon2idPasswordHasher(), $outbox, $audit, $clock),
                        new ExistingDomainLinker(new MysqlDomainAssignmentStore(...$db), $reads, $outbox, $audit, $clock),
                        new ExistingDomainMatcher(new MysqlDomainMatchStore(...$db), $shared, $reads, $hash, Resolve::get($c, SwitchReader::class), $outbox, $audit, $clock),
                        new RenewalGuard(new MysqlRenewalGuardStore($db[0], $db[1]), $settings, $circuit, $writesOn, static function (array $renewal) use ($c): void {
                            self::provisioningAlerts($c)->renewedWithoutPayment($renewal['id'], $renewal['name'], $renewal['registrar'], $renewal['expires_before'], $renewal['expires_at']);
                        }, $audit, $clock, $appEnv),
                    ],
                    $hash,
                );
            }, hostingRenewals: static fn (): HostingRenewalRun => self::hostingRenewals($c), hostingCreditRenewals: static fn (): HostingCreditRenewalRun => new HostingCreditRenewalRun(
                new MysqlHostingCreditRenewalStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                Resolve::get($c, AccountCredit::class),
                new MysqlBillingStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                Resolve::get($c, EmailOutbox::class),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
                Resolve::get($c, Logger::class),
            ), hostingSuspensions: static fn (): HostingSuspensionRun => self::hostingSuspensions($c, $appEnv), hostingDeletions: static fn (): HostingDeletionRun => self::hostingDeletions($c, $appEnv), credentialReviews: static fn (): CredentialReviewReminders => new CredentialReviewReminders(
                new MysqlProviderCredentialStatus(Resolve::get($c, Repository::class)),
                ProviderConnection::environmentFor($appEnv),
                new SystemClock(),
                self::provisioningAlerts($c)->credentialReviewDue(...),
            ), outsideDomains: static fn (): OutsideDomainWorker => self::outsideDomainWorker($c, $appEnv), reconciliations: static fn (): array => self::reconciliations($c, $appEnv), hostingLinks: static fn (): HostingDomainLinker => self::hostingLinker($c, $appEnv)));
            // Payments worker (THREAT-MODEL-PAYMENTS.md PY-3): the only process with the payments
            // intake secret key and the payments key ring; it cannot read provider credentials.
            $registry->register(new PaymentsWorkCommand(static function () use ($c): CredentialIntakeWorker {
                $public = getenv('PAYMENTS_INTAKE_PUBLIC_KEY');
                $secret = getenv('PAYMENTS_INTAKE_SECRET_KEY');
                if (!is_string($public) || !is_string($secret) || $public === '' || $secret === '') {
                    throw new \InvalidArgumentException('PAYMENTS_INTAKE_PUBLIC_KEY and PAYMENTS_INTAKE_SECRET_KEY must be set.');
                }
                $ring = KeyRing::fromNamedProcessEnvironment('PAYMENTS_CREDENTIAL_KEYS', 'PAYMENTS_CREDENTIAL_ACTIVE_KEY', '(payments worker only)')
                    ?? throw new \InvalidArgumentException('PAYMENTS_CREDENTIAL_KEYS and PAYMENTS_CREDENTIAL_ACTIVE_KEY must be set.');
                $env = Resolve::get($c, Configuration::class)->get('app.env');
                $connection = Resolve::get($c, Connection::class);
                $repository = Resolve::get($c, Repository::class);

                return new CredentialIntakeWorker(
                    ProviderConnection::environmentFor(is_string($env) ? $env : ''),
                    new MysqlCredentialIntake($connection, $repository, Resolve::get($c, TransactionManager::class)),
                    SealedBox::forOpening($public, $secret, 'PAYMENTS_INTAKE'),
                    new MysqlProviderCredentialStore($connection, $repository, new SecretCipher($ring), CredentialTable::PaymentGateways),
                    Resolve::get($c, StaffDirectory::class),
                    Resolve::get($c, EmailOutbox::class),
                    Resolve::get($c, AuditTrail::class),
                    new SystemClock(),
                    Resolve::get($c, Logger::class),
                    paymentGateways: true,
                );
            }, $console, null, static fn (): CheckoutStarter => self::paymentSteps($c)[0], static fn (): PaymentVerifier => self::paymentSteps($c)[1], static function () use ($c): InvoiceExpiry {
                $connection = Resolve::get($c, Connection::class);
                $repository = Resolve::get($c, Repository::class);
                $transactions = Resolve::get($c, TransactionManager::class);

                return new InvoiceExpiry(
                    new MysqlInvoiceExpiryStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions)),
                    Resolve::get($c, AuditTrail::class),
                    new SystemClock(),
                    Resolve::get($c, Logger::class),
                );
            }, static fn (): RefundPayouts => self::paymentSteps($c)[2], static fn (): OrderCompensations => self::compensations($c), static fn (): WebhookSecretCopies => self::webhookSecrets($c), static fn (): PaymentReconciliation => self::paymentReconciliation($c), static fn (): BankTransferWork => self::bankTransfers($c)));
            $registry->register(new StaffBootstrapCommand(
                static fn (): StaffInvitations => Resolve::get($c, StaffInvitations::class),
                $console,
                static fn (): FounderBootstrap => new FounderBootstrap(
                    Resolve::get($c, StaffDirectory::class),
                    Resolve::get($c, TransactionManager::class),
                    new SystemClock(),
                    Resolve::get($c, AuditTrail::class),
                    Resolve::get($c, EmailOutbox::class),
                ),
            ));
            // §6.30: operator reset of a staff member's sign-in.
            $registry->register(new StaffResetSignInCommand(
                static fn (): StaffSignInReset => new StaffSignInReset(
                    Resolve::get($c, StaffPasskeyStore::class),
                    Resolve::get($c, StaffCredentialStore::class),
                    Resolve::get($c, StaffSessions::class),
                    Resolve::get($c, TransactionManager::class),
                    Resolve::get($c, EmailOutbox::class),
                    new SystemClock(),
                    Resolve::get($c, AuditTrail::class),
                ),
                $console,
            ));

            return $registry;
        });
    }

    /** @return non-empty-array<string, string> provider => cost snapshot environment */
    private static function costEnvironments(): array
    {
        return [
            DomainNameApiClient::PROVIDER => getenv('DOMAINNAMEAPI_ENVIRONMENT') === 'ote' ? 'ote' : 'live',
            NamecheapClient::PROVIDER => getenv('NAMECHEAP_ENVIRONMENT') === 'sandbox' ? 'sandbox' : 'live',
            DynadotClient::PROVIDER => getenv('DYNADOT_ENVIRONMENT') === 'sandbox' ? 'sandbox' : 'live',
            Go54Client::PROVIDER => Go54Client::ENVIRONMENT,
            // SP-10: the Spaceship price list has no sandbox.
            SpaceshipClient::PROVIDER => SpaceshipClient::ENVIRONMENT,
        ];
    }

    /** Port-43 WHOIS for the availability check (DS-15 to DS-19); provider worker only. */
    private static function whoisAvailability(Container $c): WhoisAvailability
    {
        $redis = Resolve::get($c, RedisClient::class);
        $limiter = new RedisRateLimiter($redis);
        $whois = new WhoisClient();

        return new WhoisAvailability($whois, new WhoisServerDirectory($whois, $redis, $limiter), $limiter, CommerceProvider::privateExtensions($redis));
    }

    /** THREAT-MODEL-RECONCILIATION.md: when a company is compared, and what is written and emailed about it. */
    private static function nightlyRun(Container $c): NightlyRun
    {
        $logger = Resolve::get($c, Logger::class);

        return new NightlyRun(self::reconciliationStore($c), new ReconciliationAlerts(Resolve::get($c, StaffDirectory::class), Resolve::get($c, EmailOutbox::class), $logger), Resolve::get($c, AuditTrail::class), new SystemClock(), $logger);
    }

    private static function reconciliationStore(Container $c): MysqlReconciliationStore
    {
        return new MysqlReconciliationStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class));
    }

    /** RC-2: in the payments worker, the only process that can open the gateway keys (PY-3). */
    private static function paymentReconciliation(Container $c): PaymentReconciliation
    {
        $env = Resolve::get($c, Configuration::class)->get('app.env');

        return new PaymentReconciliation(
            new MysqlOurPayments(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class), ProviderConnection::environmentFor(is_string($env) ? $env : '')),
            self::paymentGateways($c),
            self::reconciliationStore($c),
            self::nightlyRun($c),
            new SystemClock(),
        );
    }

    /** @return list<DomainReconciliation|HostingReconciliation> RC-5, RC-7 */
    private static function reconciliations(Container $c, string $appEnv): array
    {
        $repository = Resolve::get($c, Repository::class);
        $night = self::nightlyRun($c);

        return [
            new DomainReconciliation(new MysqlOurDomains($repository), $night, new SystemClock()),
            new HostingReconciliation(
                new MysqlHostingServerStore(Resolve::get($c, Connection::class), $repository, Resolve::get($c, TransactionManager::class)),
                $appEnv === 'production' ? new WhmAccountLister(self::whm($c)) : new SimulatedAccountLister($repository, $appEnv),
                new MysqlOurHosting($repository),
                $night,
                new SystemClock(),
            ),
        ];
    }

    private static function paymentGateways(Container $c): ConfiguredPaymentGateways
    {
        $ring = KeyRing::fromNamedProcessEnvironment('PAYMENTS_CREDENTIAL_KEYS', 'PAYMENTS_CREDENTIAL_ACTIVE_KEY', '(payments worker only)')
            ?? throw new \InvalidArgumentException('PAYMENTS_CREDENTIAL_KEYS and PAYMENTS_CREDENTIAL_ACTIVE_KEY must be set.');
        $env = Resolve::get($c, Configuration::class)->get('app.env');
        $env = is_string($env) ? $env : '';

        return new ConfiguredPaymentGateways(
            new MysqlProviderCredentialStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), new SecretCipher($ring), CredentialTable::PaymentGateways),
            ProviderConnection::environmentFor($env),
            GatewayMode::forEnvironment($env),
            calls: new RedisServiceCallLog(static fn (): RedisClient => Resolve::get($c, RedisClient::class)),
        );
    }

    /** The webhook secrets' own copies (WK-3): needs both rings, so only the payments worker builds it. */
    private static function webhookSecrets(Container $c): WebhookSecretCopies
    {
        $payments = KeyRing::fromNamedProcessEnvironment('PAYMENTS_CREDENTIAL_KEYS', 'PAYMENTS_CREDENTIAL_ACTIVE_KEY', '(payments worker only)')
            ?? throw new \InvalidArgumentException('PAYMENTS_CREDENTIAL_KEYS and PAYMENTS_CREDENTIAL_ACTIVE_KEY must be set.');
        $webhooks = KeyRing::fromNamedProcessEnvironment('PAYMENTS_WEBHOOK_KEYS', 'PAYMENTS_WEBHOOK_ACTIVE_KEY', '(payments-web and payments worker only)')
            ?? throw new \InvalidArgumentException('PAYMENTS_WEBHOOK_KEYS and PAYMENTS_WEBHOOK_ACTIVE_KEY must be set.');
        $env = Resolve::get($c, Configuration::class)->get('app.env');
        $env = is_string($env) ? $env : '';
        $connection = Resolve::get($c, Connection::class);
        $repository = Resolve::get($c, Repository::class);

        return new WebhookSecretCopies(
            ProviderConnection::environmentFor($env),
            GatewayMode::forEnvironment($env),
            new MysqlProviderCredentialStore($connection, $repository, new SecretCipher($payments), CredentialTable::PaymentGateways),
            new MysqlProviderCredentialStore($connection, $repository, new SecretCipher($webhooks), CredentialTable::WebhookSecrets),
            new SystemClock(),
            Resolve::get($c, Logger::class),
        );
    }

    /**
     * The payments worker's checkout, verify and refund payout steps (PY-6,
     * PY-8, PY-27): only this process can decrypt gateway keys, so only it
     * calls a gateway.
     *
     * @return array{0: CheckoutStarter, 1: PaymentVerifier, 2: RefundPayouts}
     */
    private static function paymentSteps(Container $c): array
    {
        $configuration = Resolve::get($c, Configuration::class);
        $appUrl = $configuration->get('app.url');
        $connection = Resolve::get($c, Connection::class);
        $repository = Resolve::get($c, Repository::class);
        $transactions = Resolve::get($c, TransactionManager::class);
        $ledger = new MysqlLedger($connection, $repository, $transactions);
        $store = new MysqlPaymentAttemptStore($connection, $repository, $transactions, $ledger);
        $refunds = new MysqlRefundStore($connection, $repository, $transactions, $ledger);
        $gateways = self::paymentGateways($c);
        $audit = Resolve::get($c, AuditTrail::class);
        $logger = Resolve::get($c, Logger::class);

        return [
            new CheckoutStarter($store, $gateways, is_string($appUrl) ? $appUrl : '', $audit, new SystemClock(), $logger),
            new PaymentVerifier($store, $gateways, $audit, new SystemClock(), $logger, new PaymentNotices(
                $store,
                Resolve::get($c, StaffDirectory::class),
                Resolve::get($c, EmailOutbox::class),
                $logger,
            )),
            new RefundPayouts($refunds, $gateways, $audit, new SystemClock(), $logger, new RefundStaffNotices(
                $refunds,
                Resolve::get($c, StaffDirectory::class),
                Resolve::get($c, EmailOutbox::class),
                $logger,
            ), new ExternalRefunds(
                new MysqlExternalRefundStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                $gateways,
                Resolve::get($c, StaffDirectory::class),
                Resolve::get($c, EmailOutbox::class),
                $audit,
                new SystemClock(),
                $logger,
            )),
        ];
    }

    /** THREAT-MODEL-PAYMENTS.md BT-4, BT-5: only this process holds the Paystack key, so only it asks for account numbers and checks transfers. */
    private static function bankTransfers(Container $c): BankTransferWork
    {
        $connection = Resolve::get($c, Connection::class);
        $repository = Resolve::get($c, Repository::class);
        $transactions = Resolve::get($c, TransactionManager::class);
        $ledger = new MysqlLedger($connection, $repository, $transactions);
        $store = new MysqlBankTransferStore($connection, $repository, $transactions, $ledger);
        $gateway = self::paymentGateways($c)->transferAccounts();
        $audit = Resolve::get($c, AuditTrail::class);
        $logger = Resolve::get($c, Logger::class);
        $staff = Resolve::get($c, StaffDirectory::class);
        $outbox = Resolve::get($c, EmailOutbox::class);

        return new BankTransferWork(
            new TransferAccountIssuer($store, $gateway, $audit, new SystemClock(), $logger),
            new BankTransferReceipts($store, $gateway, $audit, new SystemClock(), $logger, new PaymentNotices(
                new MysqlPaymentAttemptStore($connection, $repository, $transactions, $ledger),
                $staff,
                $outbox,
                $logger,
            ), new TransferAlerts($staff, $outbox, new RedisRateLimiter(Resolve::get($c, RedisClient::class)), $logger)),
        );
    }

    /** PV-34: automatic refunds of undelivered lines; database only, the payout step sends the money. */
    private static function compensations(Container $c): OrderCompensations
    {
        $connection = Resolve::get($c, Connection::class);
        $repository = Resolve::get($c, Repository::class);
        $transactions = Resolve::get($c, TransactionManager::class);
        $refunds = new MysqlRefundStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions));
        $logger = Resolve::get($c, Logger::class);
        $outbox = Resolve::get($c, EmailOutbox::class);

        return new OrderCompensations(
            $refunds,
            Resolve::get($c, AuditTrail::class),
            new SystemClock(),
            $logger,
            new RefundStaffNotices($refunds, Resolve::get($c, StaffDirectory::class), $outbox, $logger),
            new RefundCustomerNotice($refunds, $outbox, $logger),
            self::provisioningAlerts($c),
        );
    }

    /** Provisioning PV-41 to PV-47: staff hear about orders that need them (bound in CommerceProvider). */
    private static function provisioningAlerts(Container $c): ProvisioningStaffAlerts
    {
        return Resolve::get($c, ProvisioningStaffAlerts::class);
    }

    public function boot(Application $application): void
    {
    }

    /** @return list<string> the app's own host from APP_URL, a live PaxofiCloud name (PV-352) */
    private static function appHost(): array
    {
        $host = parse_url((string) getenv('APP_URL'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? [strtolower($host)] : [];
    }

    /** PV-400: what an earlier holder of a name left on our DNS servers goes before the next holder's zone is made. */
    private static function leftoverZones(Container $c): LeftoverZones
    {
        return new LeftoverZones(
            new MysqlZoneCleanupStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            Resolve::get($c, AuditTrail::class),
            new SystemClock(),
            self::outsideDomains($c),
        );
    }

    private static function outsideDomains(Container $c): MysqlOutsideDomainStore
    {
        return new MysqlOutsideDomainStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class));
    }

    /** Provisioning §4.51: proofs, name servers and zones of domains registered elsewhere. */
    private static function outsideDomainWorker(Container $c, string $appEnv): OutsideDomainWorker
    {
        return new OutsideDomainWorker(
            self::outsideDomains($c),
            self::domainProofs($appEnv),
            $appEnv === 'production' ? new PublicNameServerReader() : new SimulatedPublicNameServers($appEnv, new PublicNameServerReader()),
            $appEnv === 'production' ? self::powerDns($c, $appEnv) : [new SimulatedDnsZones($appEnv)],
            Resolve::get($c, AuditTrail::class),
            new SystemClock(),
        );
    }

    /**
     * Our PowerDNS primary (ADR-003 rules 5, 6 and 10; domain management DM-17):
     * none until POWERDNS_API_URL names its private API address, so a
     * production without DNS servers keeps every real-domain change with
     * staff. Writes still need DNS_WRITES=enabled.
     *
     * @return list<DnsZones>
     */
    private static function powerDns(Container $c, string $appEnv): array
    {
        $url = (string) getenv('POWERDNS_API_URL');
        if ($url === '') {
            return [];
        }
        $caFile = (string) getenv('POWERDNS_API_CA_FILE');
        $endpoint = PowerDnsZones::endpoint($url, $caFile === '' ? null : $caFile);

        return [new PowerDnsZones(
            new ProviderHttpClient([$endpoint], connectTimeoutMs: 5_000, totalTimeoutMs: 30_000, maxResponseBytes: 1_048_576),
            $endpoint,
            new MysqlProviderCredentialStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), new SecretCipher(KeyRing::fromProcessEnvironment())),
            ProviderConnection::PowerDns->credentialId(ProviderConnection::environmentFor($appEnv)),
            new DnsWriteGuard(DnsWriteGuard::writesEnabled((string) getenv('DNS_WRITES'), $appEnv), Resolve::get($c, AuditTrail::class), Resolve::get($c, SwitchReader::class)),
        )];
    }

    /**
     * Check now (THREAT-MODEL-SERVICE-STATUS.md SS-1, SS-7): each service's fixed host, from the
     * adapter's own endpoint and this deployment's environment setting. A service whose setting
     * cannot be read is left out, and its check answers "not set up".
     *
     * @return array<string, string> host by MonitoredService value
     */
    private static function serviceHosts(string $appEnv): array
    {
        $endpoints = [
            MonitoredService::DomainNameApi->value => static fn (): ProviderEndpoint => DomainNameApiClient::endpoint(DomainNameApiEnvironment::fromSetting((string) getenv('DOMAINNAMEAPI_ENVIRONMENT'), $appEnv)),
            MonitoredService::Go54->value => Go54Client::endpoint(...),
            MonitoredService::Namecheap->value => static fn (): ProviderEndpoint => NamecheapClient::endpoint(NamecheapEnvironment::fromSetting((string) getenv('NAMECHEAP_ENVIRONMENT'), $appEnv)),
            MonitoredService::Dynadot->value => static fn (): ProviderEndpoint => DynadotClient::endpoint(DynadotEnvironment::fromSetting((string) getenv('DYNADOT_ENVIRONMENT'), $appEnv)),
            MonitoredService::Spaceship->value => SpaceshipClient::endpoint(...),
            MonitoredService::Paystack->value => PaystackClient::endpoint(...),
            MonitoredService::Flutterwave->value => FlutterwaveClient::endpoint(...),
            MonitoredService::Brevo->value => BrevoEmailSender::endpoint(...),
            MonitoredService::Resend->value => ResendEmailSender::endpoint(...),
            MonitoredService::Postmark->value => PostmarkEmailSender::endpoint(...),
            MonitoredService::ExchangeRates->value => ExchangeRateApiSource::endpoint(...),
            MonitoredService::Turnstile->value => TurnstileVerification::endpoint(...),
            MonitoredService::PwnedPasswords->value => PwnedPasswordsRangeCheck::endpoint(...),
            MonitoredService::RdapDirectory->value => RdapBootstrap::endpoint(...),
        ];
        $hosts = [];
        foreach ($endpoints as $service => $endpoint) {
            try {
                $hosts[$service] = $endpoint()->host;
            } catch (\InvalidArgumentException) {
                // An unreadable environment setting: the check says "not set up" rather than guess a host.
            }
        }

        return $hosts;
    }

    private static function domainLocks(Container $c): MysqlDomainLocks
    {
        return new MysqlDomainLocks(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class), self::domainPrivacyStore($c));
    }

    private static function domainPrivacyStore(Container $c): MysqlDomainPrivacyStore
    {
        return new MysqlDomainPrivacyStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class));
    }

    private static function provisioningJobs(Container $c): MysqlProvisioningJobStore
    {
        return new MysqlProvisioningJobStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class));
    }

    /**
     * Creating, changing and renewing hosting accounts (THREAT-MODEL-HOSTING.md HO-11, HO-42, HO-47).
     *
     * @return list<HostingChangeHandler|HostingCreateHandler|HostingRenewHandler>
     */
    private static function hostingHandlers(Container $c, string $appEnv): array
    {
        [$connection, $repository, $transactions] = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)];

        return [new HostingCreateHandler(
            new MysqlHostingServiceStore($connection, $repository, $transactions),
            new MysqlHostingServerStore($connection, $repository, $transactions),
            new MysqlHostingDomainStore($connection, $repository),
            self::domainProofs($appEnv),
            self::hostingAccounts($c, $appEnv),
            self::hostingGuard($c, $appEnv),
            Resolve::get($c, AuditTrail::class),
            new SystemClock(),
        ), new HostingChangeHandler(
            new MysqlHostingPlanChangeStore($connection, $repository, $transactions),
            self::packageSwitch($c, $appEnv),
            Resolve::get($c, AuditTrail::class),
            new SystemClock(),
        ), new HostingRenewHandler(new MysqlHostingRenewalStore($connection, $repository, $transactions), new MysqlHostingClosureStore($connection, $repository, $transactions), Resolve::get($c, AuditTrail::class), new SystemClock())];
    }

    /** HO-44 to HO-49: renewal invoices and reminders; no server is contacted. */
    private static function hostingRenewals(Container $c): HostingRenewalRun
    {
        [$connection, $repository, $transactions] = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)];
        $terms = Resolve::get($c, Configuration::class)->get('identity.terms_version');

        $renewals = new MysqlHostingRenewalStore($connection, $repository, $transactions);

        return new HostingRenewalRun(
            $renewals,
            new HostingRenewalInvoices(
                $renewals,
                new MysqlHostingPlanStore($connection, $repository, $transactions, Resolve::get($c, CatalogueStore::class)),
                new MysqlBillingStore($connection, $repository),
                new MysqlTaxRateStore($connection, $repository),
                Resolve::get($c, MysqlOrderStore::class),
                Resolve::get($c, AuditTrail::class),
                is_string($terms) ? $terms : '',
            ),
            new MysqlNamedLock($repository),
            Resolve::get($c, EmailOutbox::class),
            Resolve::get($c, AuditTrail::class),
            new SystemClock(),
            self::provisioningAlerts($c)->hostingNotRenewed(...),
            Resolve::get($c, Logger::class),
        );
    }

    /** HO-50 to HO-56: stops, brings back and ends hosting. It has no way to delete an account. */
    private static function hostingSuspensions(Container $c, string $appEnv): HostingSuspensionRun
    {
        [$connection, $repository, $transactions] = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)];
        $alerts = self::provisioningAlerts($c);

        return new HostingSuspensionRun(
            new MysqlHostingSuspensionStore($connection, $repository, $transactions),
            new MysqlHostingClosureStore($connection, $repository, $transactions),
            new HostingSuspender(new MysqlHostingServerStore($connection, $repository, $transactions), self::hostingAccounts($c, $appEnv), self::hostingGuard($c, $appEnv)),
            Resolve::get($c, EmailOutbox::class),
            Resolve::get($c, AuditTrail::class),
            new SystemClock(),
            $alerts->hostingStateNeedsStaff(...),
            $alerts->hostingSuspensionsHeld(...),
            Resolve::get($c, Logger::class),
        );
    }

    /** HO-86 to HO-91. The only place that opens the token for deleting (HO-88). */
    private static function hostingDeletions(Container $c, string $appEnv): HostingDeletionRun
    {
        [$connection, $repository, $transactions] = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)];

        return new HostingDeletionRun(
            new MysqlHostingDeletionStore($connection, $repository, $transactions),
            new MysqlHostingServerStore($connection, $repository, $transactions),
            $appEnv === 'production'
                ? new WhmHostingRemovals(new WhmRemovalClient(self::whmTransport(), self::whmToken($c, ProviderConnection::WhmDelete), self::whmSuffix($c)))
                : new SimulatedHostingRemovals(self::simulatedHosting($c, $appEnv), $connection, $repository, new SystemClock()),
            new HostingDeletionGuard(HostingWriteGuard::ceiling((string) getenv('HOSTING_DELETIONS'), $appEnv), self::hostingGuard($c, $appEnv), Resolve::get($c, SwitchReader::class)),
            new MysqlHostingSuspensionStore($connection, $repository, $transactions),
            Resolve::get($c, EmailOutbox::class),
            Resolve::get($c, AuditTrail::class),
            new SystemClock(),
            self::provisioningAlerts($c)->hostingDeletionNeedsStaff(...),
            Resolve::get($c, Logger::class),
        );
    }

    private static function packageSwitch(Container $c, string $appEnv): HostingPackageSwitch
    {
        return new HostingPackageSwitch(
            new MysqlHostingServerStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
            self::hostingAccounts($c, $appEnv),
            self::hostingGuard($c, $appEnv),
        );
    }

    /** HO-41 to HO-43: checks a plan, applies one with nothing to pay and books its credit. */
    private static function planChanges(Container $c, string $appEnv): HostingPlanChangeWorker
    {
        [$connection, $repository, $transactions] = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)];
        $refunds = new MysqlRefundStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions));
        $logger = Resolve::get($c, Logger::class);
        $outbox = Resolve::get($c, EmailOutbox::class);

        return new HostingPlanChangeWorker(
            new MysqlHostingPlanChangeStore($connection, $repository, $transactions),
            new MysqlHostingServerStore($connection, $repository, $transactions),
            self::hostingAccounts($c, $appEnv),
            self::packageSwitch($c, $appEnv),
            $refunds,
            Resolve::get($c, AuditTrail::class),
            new SystemClock(),
            new RefundStaffNotices($refunds, Resolve::get($c, StaffDirectory::class), $outbox, $logger),
            new RefundCustomerNotice($refunds, $outbox, $logger),
        );
    }

    /** HO-99 to HO-101: test sites obey the "DNS writes" switch too, though their name servers are simulated. */
    private static function hostingLinker(Container $c, string $appEnv): HostingDomainLinker
    {
        [$connection, $repository, $transactions] = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)];
        $domains = new MysqlDomainPrivacyStore($connection, $repository, $transactions);

        return new HostingDomainLinker(
            new MysqlHostingLinkStore($connection, $repository),
            $domains,
            new MysqlDnsZoneStore($connection, $repository, $transactions, $domains),
            new MysqlHostingReadingStore($connection, $repository),
            new MysqlProvisioningNoticeStore($repository),
            Resolve::get($c, EmailOutbox::class),
            Resolve::get($c, AuditTrail::class),
            Resolve::get($c, SwitchReader::class),
            $appEnv !== 'production' || DnsWriteGuard::writesEnabled((string) getenv('DNS_WRITES'), $appEnv),
            self::hostingAccounts($c, $appEnv)->simulated(),
            new SystemClock(),
            Resolve::get($c, Logger::class),
        );
    }

    private static function hostingGuard(Container $c, string $appEnv): HostingWriteGuard
    {
        return new HostingWriteGuard(HostingWriteGuard::ceiling((string) getenv('HOSTING_WRITES'), $appEnv), Resolve::get($c, SwitchReader::class));
    }

    private static function domainProofs(string $appEnv): HostingDomainProofReader
    {
        return $appEnv === 'production' ? new PublicDnsProofReader() : new SimulatedDomainProofs($appEnv, new PublicDnsProofReader());
    }

    private static function simulatedHosting(Container $c, string $appEnv): SimulatedHostingAccounts
    {
        return new SimulatedHostingAccounts(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), new SystemClock(), $appEnv);
    }

    /** HO-6: production talks to real servers, every other site to the simulated one. */
    private static function hostingServerReadings(Container $c, string $appEnv): HostingServerReadings
    {
        $repository = Resolve::get($c, Repository::class);
        $servers = new MysqlHostingServerStore(Resolve::get($c, Connection::class), $repository, Resolve::get($c, TransactionManager::class));
        $clock = new SystemClock();
        if ($appEnv !== 'production') {
            return new HostingServerReadings($servers, new SimulatedHostingServers($appEnv, self::simulatedHosting($c, $appEnv)->count(...)), $clock);
        }

        return new HostingServerReadings($servers, new WhmServerReader(self::whm($c)), $clock, new HostingTokenReminders(
            $servers,
            new MysqlProviderCredentialStatus($repository),
            $clock,
            self::provisioningAlerts($c)->hostingTokenExpires(...),
        ));
    }

    /** HO-4, HO-5: each server at its own address with its own token, opened only at the moment of a call. */
    private static function whm(Container $c): WhmClient
    {
        return new WhmClient(self::whmTransport(), self::whmToken($c, ProviderConnection::Whm), self::whmSuffix($c));
    }

    /** @return \Closure(ProviderEndpoint, int): ProviderTransport */
    private static function whmTransport(): \Closure
    {
        return static fn (ProviderEndpoint $endpoint, int $seconds): ProviderTransport => new ProviderHttpClient([$endpoint], connectTimeoutMs: 5_000, totalTimeoutMs: $seconds * 1000, maxResponseBytes: WhmClient::MAX_RESPONSE_BYTES);
    }

    /** @return \Closure(HostingServer): ?ProviderCredential */
    private static function whmToken(Container $c, ProviderConnection $which): \Closure
    {
        return static function (HostingServer $server) use ($c, $which): ?ProviderCredential {
            $store = new MysqlProviderCredentialStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), new SecretCipher(KeyRing::fromProcessEnvironment()));
            try {
                return $store->load($which->credentialId('prod', $server->id));
            } catch (\OutOfBoundsException) {
                return null;
            }
        };
    }

    private static function whmSuffix(Container $c): string
    {
        $suffix = Resolve::get($c, Configuration::class)->get('app.hosting_server_suffix');

        return is_string($suffix) ? $suffix : '';
    }

    /** HO-11: one breaker per server. Its email names registrars, so it is not sent; the Hosting servers page and the job show the fault. */
    private static function hostingAccounts(Container $c, string $appEnv): HostingAccounts
    {
        return new CircuitBreakingHostingAccounts(
            $appEnv === 'production' ? new WhmHostingAccounts(self::whm($c)) : self::simulatedHosting($c, $appEnv),
            new RegistrarCircuit(Resolve::get($c, RedisClient::class), Resolve::get($c, AuditTrail::class), Resolve::get($c, Logger::class)),
        );
    }
}
