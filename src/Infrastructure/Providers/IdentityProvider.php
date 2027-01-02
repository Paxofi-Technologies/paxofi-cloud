<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Providers;

use PaxofiCloud\Application\Contracts\CustomerNoticeStore;
use PaxofiCloud\Application\Contracts\StaffNoticeStore;
use PaxofiCloud\Application\Domains\Existing\DomainAssignments;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainsAdmin;
use PaxofiCloud\Application\Domains\Existing\RenewalGuardAdmin;
use PaxofiCloud\Application\Notifications\CustomerNotices;
use PaxofiCloud\Application\Notifications\StaffNotices;
use PaxofiCloud\Application\Hosting\HostingTestCustomers;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingSalesStore;
use PaxofiCloud\Application\Operations\Switches\CachedOrderLevels;
use PaxofiCloud\Application\Operations\Switches\OrderLevels;
use PaxofiCloud\Http\Controllers\Admin\AdminExistingDomainsController;
use PaxofiCloud\Http\Controllers\Admin\AdminNotificationsController;
use PaxofiCloud\Http\Controllers\NotificationsController;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAbuseHoldStore;
use PaxofiCloud\Application\Domains\Abuse\DomainAbuseHolds;
use PaxofiCloud\Application\Domains\Dns\Outside\StaffOutsideDomains;
use PaxofiCloud\Application\Domains\Dns\StaffDomainDns;
use PaxofiCloud\Infrastructure\Domains\MysqlOutsideDomainStore;
use PaxofiCloud\Application\Monitoring\ServiceStatus;
use PaxofiCloud\Http\Controllers\Admin\AdminServiceStatusController;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainAssignmentStore;
use PaxofiCloud\Infrastructure\Domains\MysqlExistingDomainStore;
use PaxofiCloud\Infrastructure\Domains\MysqlRenewalGuardStore;
use PaxofiCloud\Infrastructure\Domains\MysqlSharedEmailStore;
use PaxofiCloud\Infrastructure\Database\MysqlNamedLock;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingClosureStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingDeletionStore;
use PaxofiCloud\Infrastructure\Monitoring\RedisServiceCallLog;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Application\Audit\AuditLogViewer;
use PaxofiCloud\Application\Email\Delivery\DeliveryReports;
use PaxofiCloud\Application\Email\Delivery\EmailDeliveryViewer;
use PaxofiCloud\Http\Controllers\Admin\AdminEmailDeliveriesController;
use PaxofiCloud\Http\Controllers\EmailWebhookController;
use PaxofiCloud\Infrastructure\Email\DeliveryReportSources;
use PaxofiCloud\Infrastructure\Email\MysqlEmailDeliveryEvents;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\AuditLog;
use PaxofiCloud\Application\Contracts\AuditLogSearch;
use PaxofiCloud\Application\Contracts\BreachedPasswordCheck;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\HumanVerification;
use PaxofiCloud\Application\Contracts\MfaStore;
use PaxofiCloud\Application\Contracts\SignInStore;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Domains\RegistrarCheckHealth;
use PaxofiCloud\Application\Identity\Challenge\ChallengeGate;
use PaxofiCloud\Application\Identity\Mfa\CompleteMfaSignIn;
use PaxofiCloud\Application\Identity\Mfa\MfaCrypto;
use PaxofiCloud\Application\Identity\Mfa\MfaSettings;
use PaxofiCloud\Application\Identity\Mfa\RecoveryCodes;
use PaxofiCloud\Application\Identity\Registration\RegisterCustomer;
use PaxofiCloud\Application\Identity\EmailChange\ConfirmEmailChange;
use PaxofiCloud\Application\Identity\EmailChange\RequestEmailChange;
use PaxofiCloud\Application\Identity\EmailChange\RevertEmailChange;
use PaxofiCloud\Application\Identity\PasswordReset\RequestPasswordReset;
use PaxofiCloud\Application\Identity\PasswordReset\ResetPassword;
use PaxofiCloud\Application\Identity\Registration\ResendVerification;
use PaxofiCloud\Application\Identity\Registration\VerifyEmail;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Identity\SignIn\SignIn;
use PaxofiCloud\Application\Identity\SignIn\SignInAlerts;
use PaxofiCloud\Application\Staff\Passkeys\StaffPasskeyRegistration;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitations;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitationCanceller;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitationResender;
use PaxofiCloud\Application\Staff\Passkeys\StaffPasskeySignIn;
use PaxofiCloud\Application\Staff\Passkeys\StaffPasskeyStepUp;
use PaxofiCloud\Application\Staff\Passkeys\StaffStepUpTokens;
use PaxofiCloud\Application\Staff\Session\StaffSessionControl;
use PaxofiCloud\Application\Staff\Session\StaffSessions;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Http\Admin\AdminGate;
use PaxofiCloud\Application\Contracts\StaffCredentialStore;
use PaxofiCloud\Application\Staff\Setup\StaffSignInSetup;
use PaxofiCloud\Application\Staff\SignIn\StaffCodeSignIn;
use PaxofiCloud\Application\Staff\SignIn\StaffSecondFactor;
use PaxofiCloud\Application\Staff\SignIn\StaffRecoveryCodeAlerts;
use PaxofiCloud\Application\Staff\SignIn\StaffRecoveryCodes;
use PaxofiCloud\Http\Controllers\Admin\AdminSessionsController;
use PaxofiCloud\Infrastructure\Notifications\MysqlCustomerNoticeStore;
use PaxofiCloud\Infrastructure\Notifications\MysqlStaffNoticeStore;
use PaxofiCloud\Infrastructure\Staff\MysqlStaffCredentialStore;
use PaxofiCloud\Http\Controllers\AccountSessionsController;
use PaxofiCloud\Http\Controllers\EmailChangeController;
use PaxofiCloud\Http\Controllers\MfaResetController;
use PaxofiCloud\Http\Controllers\Admin\AdminMfaResetsController;
use PaxofiCloud\Application\Identity\MfaReset\MfaResets;
use PaxofiCloud\Infrastructure\Identity\MysqlMfaResetStore;
use PaxofiCloud\Http\Controllers\Admin\AdminAccountController;
use PaxofiCloud\Http\Controllers\Admin\AdminAuthController;
use PaxofiCloud\Http\Controllers\Admin\AdminCodeSignInController;
use PaxofiCloud\Http\Controllers\Admin\AdminEnrolmentController;
use PaxofiCloud\Http\Controllers\Admin\AdminStaffController;
use PaxofiCloud\Infrastructure\Session\RedisStaffSessionStore;
use PaxofiCloud\Application\Staff\StaffRoles;
use PaxofiCloud\Application\Staff\StaffRoleChanges;
use PaxofiCloud\Http\Controllers\ChallengeController;
use PaxofiCloud\Http\Controllers\MfaController;
use PaxofiCloud\Infrastructure\Audit\MysqlAuditLog;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Email\MysqlEmailOutbox;
use PaxofiCloud\Infrastructure\Email\OutboxSealer;
use PaxofiCloud\Infrastructure\Identity\Argon2idPasswordHasher;
use PaxofiCloud\Infrastructure\Identity\MysqlEmailChangeStore;
use PaxofiCloud\Infrastructure\Identity\MysqlIdentityStore;
use PaxofiCloud\Infrastructure\Identity\MysqlKnownDevices;
use PaxofiCloud\Infrastructure\Identity\MysqlMfaStore;
use PaxofiCloud\Infrastructure\RateLimit\RedisRateLimiter;
use PaxofiCloud\Infrastructure\Secrets\KeyRing;
use PaxofiCloud\Infrastructure\Secrets\SecretCipher;
use PaxofiCloud\Infrastructure\Session\RedisMfaChallengeStore;
use PaxofiCloud\Infrastructure\Session\RedisSessionStore;
use PaxofiCloud\Infrastructure\Session\RedisSignInThrottle;
use PaxofiCloud\Infrastructure\Session\RedisCeremonyStore;
use PaxofiCloud\Infrastructure\Staff\MysqlStaffDirectory;
use PaxofiCloud\Infrastructure\Staff\MysqlStaffPasskeyStore;
use PaxofiCloud\Integration\WebAuthn\WebAuthnLibCeremonies;
use PaxofiCloud\Application\Contracts\StaffPasskeyStore;
use PaxofiCloud\Application\Contracts\PasskeyCeremonies;
use PaxofiCloud\Application\Contracts\CeremonyStore;
use PaxofiCloud\Infrastructure\Time\SystemClock;
use PaxofiCloud\Integration\Provider\Http\ProviderHttpClient;
use PaxofiCloud\Integration\Security\DisabledBreachedPasswordCheck;
use PaxofiCloud\Integration\Security\DisabledHumanVerification;
use PaxofiCloud\Integration\Security\PwnedPasswordsRangeCheck;
use PaxofiCloud\Integration\Security\TurnstileVerification;
use PaxofiCloud\Application\Providers\ProviderConnections;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Http\Controllers\Admin\AdminAuditLogController;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainCostsController;
use PaxofiCloud\Http\Controllers\Admin\AdminProviderConnectionsController;
use PaxofiCloud\Application\Registrar\DomainCostAdmin;
use PaxofiCloud\Infrastructure\Registrar\MysqlDomainCostStore;
use PaxofiCloud\Infrastructure\Registrar\MysqlProviderSyncRequests;
use PaxofiCloud\Integration\Registrar\DomainNameApi\DomainNameApiClient;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotClient;
use PaxofiCloud\Integration\Registrar\Go54\Go54Client;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapClient;
use PaxofiCloud\Infrastructure\Secrets\MysqlCredentialIntake;
use PaxofiCloud\Infrastructure\Secrets\MysqlProviderCredentialStatus;
use PaxofiCloud\Http\Controllers\Admin\AdminGo54ApiCheckController;
use PaxofiCloud\Application\Registrar\RegistrarApiCheckAdmin;
use PaxofiCloud\Infrastructure\Registrar\MysqlApiCheckStore;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainExtensionsController;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainSearchController;
use PaxofiCloud\Http\Controllers\Admin\AdminCatalogueSettingsController;
use PaxofiCloud\Application\Extensions\CatalogueSettingsTransfer;
use PaxofiCloud\Application\Domains\DomainLookupTest;
use PaxofiCloud\Application\Domains\DomainSearchAdmin;
use PaxofiCloud\Application\Domains\LookupCoverage;
use PaxofiCloud\Application\Domains\LookupHealth;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainSearchSettingsStore;
use PaxofiCloud\Application\Contracts\CatalogueStore;
use PaxofiCloud\Application\Hosting\HostingDeletionsAdmin;
use PaxofiCloud\Application\Hosting\HostingPlansAdmin;
use PaxofiCloud\Application\Hosting\HostingServersAdmin;
use PaxofiCloud\Application\Hosting\HostingServicesAdmin;
use PaxofiCloud\Application\Hosting\HostingStepUp;
use PaxofiCloud\Http\Controllers\Admin\AdminHostingController;
use PaxofiCloud\Http\Controllers\Admin\AdminTaxRatesController;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingPlanStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingServerStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingServiceStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingSuspensionStore;
use PaxofiCloud\Application\Billing\TaxRatesAdmin;
use PaxofiCloud\Application\Payments\PaymentFeesAdmin;
use PaxofiCloud\Application\Billing\Documents\SellerDetailsAdmin;
use PaxofiCloud\Http\Controllers\Admin\AdminSellerDetailsController;
use PaxofiCloud\Infrastructure\Billing\MysqlSellerDetailsStore;
use PaxofiCloud\Http\Controllers\Admin\AdminRefundsController;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Payments\MysqlRefundStore;
use PaxofiCloud\Application\Payments\Refunds;
use PaxofiCloud\Http\Controllers\Admin\AdminPaymentFeesController;
use PaxofiCloud\Http\Controllers\Admin\AdminCustomerCreditController;
use PaxofiCloud\Http\Controllers\Admin\AdminManualCreditsController;
use PaxofiCloud\Application\Payments\ManualCredits\ManualBankCredits;
use PaxofiCloud\Infrastructure\Payments\MysqlManualCreditStore;
use PaxofiCloud\Http\Controllers\Admin\AdminOrderCancelController;
use PaxofiCloud\Http\Controllers\Admin\AdminProvisioningJobsController;
use PaxofiCloud\Application\Provisioning\StaffJobActions;
use PaxofiCloud\Application\Domains\Privacy\StaffDomainPrivacy;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Domains\MysqlStaffDnsStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDnsZoneStore;
use PaxofiCloud\Application\Provisioning\FraudRelease;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningJobStore;
use PaxofiCloud\Application\Payments\StaffCustomerCredit;
use PaxofiCloud\Application\Payments\StaffOrderCancellation;
use PaxofiCloud\Infrastructure\Payments\MysqlCustomerCreditStore;
use PaxofiCloud\Infrastructure\Payments\MysqlInvoiceExpiryStore;
use PaxofiCloud\Http\Controllers\Admin\AdminGatewayChecksController;
use PaxofiCloud\Application\Payments\ExternalRefundCheckRequests;
use PaxofiCloud\Application\Payments\GatewayWebhookStatus;
use PaxofiCloud\Infrastructure\Payments\MysqlExternalRefundStore;
use PaxofiCloud\Infrastructure\Payments\MysqlWebhookStatusStore;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentFeeSettingsStore;
use PaxofiCloud\Application\Orders\AdminOrders;
use PaxofiCloud\Application\Billing\Documents\InvoicePdfs;
use PaxofiCloud\Http\Controllers\Admin\AdminOrdersController;
use PaxofiCloud\Infrastructure\Orders\MysqlAdminOrderSearch;
use PaxofiCloud\Infrastructure\Billing\MysqlTaxRateStore;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Extensions\ExtensionsAdmin;
use PaxofiCloud\Infrastructure\Extensions\MysqlExtensionSettingsStore;
use PaxofiCloud\Application\Contracts\FxRateStore;
use PaxofiCloud\Infrastructure\Secrets\SealedBox;
use Paxofi\Core\Application;
use Paxofi\Core\Contracts\Configuration;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\Setup\StaffSignInReset;
use PaxofiCloud\Application\Staff\Setup\StaffSignInResetByAdmin;
use PaxofiCloud\Application\Staff\StaffManagerAlerts;
use PaxofiCloud\Http\Controllers\Admin\AdminOperatingSwitchesController;
use PaxofiCloud\Http\Controllers\Admin\AdminCustomerDnsController;
use PaxofiCloud\Application\Reconciliation\ReconciliationAdmin;
use PaxofiCloud\Http\Controllers\Admin\AdminReconciliationController;
use PaxofiCloud\Http\Controllers\Admin\AdminCustomerCountsController;
use PaxofiCloud\Application\Identity\CustomerCounts;
use PaxofiCloud\Infrastructure\Identity\MysqlCustomerCountSource;
use PaxofiCloud\Http\Controllers\Admin\AdminAttentionCountsController;
use PaxofiCloud\Application\Staff\AttentionCounts;
use PaxofiCloud\Infrastructure\Staff\MysqlAttentionCountSource;
use PaxofiCloud\Application\Abuse\AbuseEmails;
use PaxofiCloud\Application\Abuse\AbuseReports;
use PaxofiCloud\Application\Abuse\StaffAbuseReports;
use PaxofiCloud\Http\Controllers\AbuseReportController;
use PaxofiCloud\Http\Controllers\Admin\AdminAbuseReportsController;
use PaxofiCloud\Infrastructure\Abuse\MysqlAbuseReportStore;
use PaxofiCloud\Http\Controllers\Admin\AdminSupportController;
use PaxofiCloud\Infrastructure\Reconciliation\MysqlReconciliationStore;
use PaxofiCloud\Http\Controllers\SupportController;
use PaxofiCloud\Application\Support\StaffSupportTickets;
use PaxofiCloud\Application\Support\SupportEmails;
use PaxofiCloud\Application\Support\SupportTickets;
use PaxofiCloud\Infrastructure\Support\MysqlStaffSupportStore;
use PaxofiCloud\Infrastructure\Support\MysqlSupportTicketStore;
use PaxofiCloud\Infrastructure\Operations\MysqlSwitchStore;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitches;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\CachedSwitchReader;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Container;
use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\Provider;
use Paxofi\Core\Contracts\RedisClient;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\AccountRoles;
use PaxofiCloud\Infrastructure\Identity\MysqlAccountRoles;
use Paxofi\Core\Contracts\TransactionManager;

/**
 * Registration and email verification for the web tier. The outbox here can
 * only seal (EMAIL_OUTBOX_PUBLIC_KEY); it can never open queued mail (E-3).
 */
final class IdentityProvider implements Provider
{
    public function register(Application $application): void
    {
        $container = $application->container();

        $container->singleton(EmailOutbox::class, static function (Container $c): EmailOutbox {
            $publicKey = getenv('EMAIL_OUTBOX_PUBLIC_KEY');
            if (!is_string($publicKey) || $publicKey === '') {
                throw new \InvalidArgumentException('EMAIL_OUTBOX_PUBLIC_KEY must be set to queue email.');
            }

            $customers = new CustomerNotices(
                new MysqlEmailOutbox(
                    Resolve::get($c, Connection::class),
                    Resolve::get($c, Repository::class),
                    OutboxSealer::forSealing($publicKey),
                    new SystemClock(),
                ),
                Resolve::get($c, CustomerNoticeStore::class),
                // Only subjects are read here (NB-3): no real address, so none can end up in a notice.
                new EmailTemplates('https://notice.invalid'),
                new SystemClock(),
                Resolve::get($c, Logger::class),
            );

            return new StaffNotices(
                $customers,
                Resolve::get($c, StaffNoticeStore::class),
                new EmailTemplates('https://notice.invalid', adminUrl: 'https://notice.invalid'),
                new SystemClock(),
                Resolve::get($c, Logger::class),
            );
        });
        $container->singleton(StaffNoticeStore::class, static fn (Container $c): StaffNoticeStore => new MysqlStaffNoticeStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)));
        $container->singleton(AdminNotificationsController::class, static fn (Container $c): AdminNotificationsController => new AdminNotificationsController(Resolve::get($c, StaffNoticeStore::class), new SystemClock()));
        $container->singleton(CustomerNoticeStore::class, static fn (Container $c): CustomerNoticeStore => new MysqlCustomerNoticeStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)));
        $container->singleton(NotificationsController::class, static fn (Container $c): NotificationsController => new NotificationsController(
            Resolve::get($c, Sessions::class),
            Resolve::get($c, CustomerNoticeStore::class),
            new SystemClock(),
        ));

        $container->singleton(RegisterCustomer::class, static function (Container $c): RegisterCustomer {
            $terms = Resolve::get($c, Configuration::class)->get('identity.terms_version');

            return new RegisterCustomer(
                new MysqlIdentityStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                Resolve::get($c, EmailOutbox::class),
                new Argon2idPasswordHasher(),
                Resolve::get($c, TransactionManager::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new SystemClock(),
                is_string($terms) ? $terms : '',
                self::breachedPasswordCheck($c),
                Resolve::get($c, ChallengeGate::class),
                Resolve::get($c, AuditTrail::class),
            );
        });

        $container->singleton(ResendVerification::class, static fn (Container $c): ResendVerification => new ResendVerification(
            new MysqlIdentityStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            Resolve::get($c, EmailOutbox::class),
            Resolve::get($c, TransactionManager::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, ChallengeGate::class),
            Resolve::get($c, AuditTrail::class),
        ));

        $container->singleton(VerifyEmail::class, static fn (Container $c): VerifyEmail => new VerifyEmail(
            new MysqlIdentityStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            Resolve::get($c, TransactionManager::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, AuditTrail::class),
        ));
        $container->singleton(RequestPasswordReset::class, static fn (Container $c): RequestPasswordReset => new RequestPasswordReset(
            new MysqlIdentityStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            Resolve::get($c, EmailOutbox::class),
            Resolve::get($c, TransactionManager::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, ChallengeGate::class),
            Resolve::get($c, AuditTrail::class),
        ));
        $container->singleton(ResetPassword::class, static fn (Container $c): ResetPassword => new ResetPassword(
            new MysqlIdentityStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            new Argon2idPasswordHasher(),
            self::breachedPasswordCheck($c),
            Resolve::get($c, TransactionManager::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, Sessions::class),
            Resolve::get($c, SignInAlerts::class),
            Resolve::get($c, AuditTrail::class),
        ));
        // Email change (THREAT-MODEL-IDENTITY §6.34).
        $container->singleton(RequestEmailChange::class, static fn (Container $c): RequestEmailChange => new RequestEmailChange(
            new MysqlEmailChangeStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            Resolve::get($c, EmailOutbox::class),
            Resolve::get($c, TransactionManager::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, MfaSettings::class),
            Resolve::get($c, SignInAlerts::class),
            Resolve::get($c, AuditTrail::class),
        ));
        $container->singleton(ConfirmEmailChange::class, static fn (Container $c): ConfirmEmailChange => new ConfirmEmailChange(
            new MysqlEmailChangeStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            Resolve::get($c, EmailOutbox::class),
            Resolve::get($c, TransactionManager::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, AuditTrail::class),
        ));
        $container->singleton(RevertEmailChange::class, static fn (Container $c): RevertEmailChange => new RevertEmailChange(
            new MysqlEmailChangeStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            new Argon2idPasswordHasher(),
            Resolve::get($c, TransactionManager::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, Sessions::class),
            Resolve::get($c, SignInAlerts::class),
            Resolve::get($c, AuditTrail::class),
        ));
        $container->singleton(EmailChangeController::class, static fn (Container $c): EmailChangeController => new EmailChangeController(
            Resolve::get($c, RequestEmailChange::class),
            Resolve::get($c, ConfirmEmailChange::class),
            Resolve::get($c, RevertEmailChange::class),
            Resolve::get($c, Sessions::class),
        ));
        // THREAT-MODEL-IDENTITY §6.35: support-led two-step reset with a 24-hour cancel window.
        $container->singleton(MfaResets::class, static fn (Container $c): MfaResets => new MfaResets(
            new MysqlMfaResetStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            Resolve::get($c, TransactionManager::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, StaffAuthorizer::class),
            static function (string $staffId, string $code, ClientContext $client) use ($c): bool {
                $secondFactor = self::staffSecondFactor($c);

                return $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client);
            },
            Resolve::get($c, EmailOutbox::class),
            Resolve::get($c, Sessions::class),
            Resolve::get($c, SignInAlerts::class),
            Resolve::get($c, AuditTrail::class),
        ));
        $container->singleton(MfaResetController::class, static fn (Container $c): MfaResetController => new MfaResetController(
            Resolve::get($c, MfaResets::class),
            Resolve::get($c, Sessions::class),
        ));
        $container->singleton(AdminMfaResetsController::class, static fn (Container $c): AdminMfaResetsController => new AdminMfaResetsController(
            Resolve::get($c, MfaResets::class),
        ));
        // THREAT-MODEL-OPERATING-SWITCHES: the admin-console switches, fail closed, cached 30 seconds.
        $container->singleton(SwitchReader::class, static fn (Container $c): SwitchReader => new CachedSwitchReader(
            static fn (): array => (new MysqlSwitchStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)))->onSwitches(),
            new SystemClock(),
        ));
        // OS-14, OS-18: the "New domain orders" settings, Paused when they cannot be read.
        $container->singleton(OrderLevels::class, static fn (Container $c): OrderLevels => new CachedOrderLevels(
            static fn (): array => (new MysqlSwitchStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)))->orderLevels(),
            new SystemClock(),
        ));
        $container->singleton(OperatingSwitches::class, static function (Container $c): OperatingSwitches {
            $appEnv = Resolve::get($c, Configuration::class)->get('app.env');
            $appEnv = is_string($appEnv) ? $appEnv : '';
            $alerts = new StaffManagerAlerts(Resolve::get($c, StaffDirectory::class), Resolve::get($c, EmailOutbox::class), Resolve::get($c, Logger::class));

            return new OperatingSwitches(
                new MysqlSwitchStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                Resolve::get($c, TransactionManager::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new SystemClock(),
                Resolve::get($c, StaffAuthorizer::class),
                static function (string $staffId, string $code, ClientContext $client) use ($c): bool {
                    $secondFactor = self::staffSecondFactor($c);

                    return $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client);
                },
                static function (string $action, OperatingSwitch $switch, string $scope, string $level) use ($alerts): void {
                    $alerts->send(EmailTemplates::OPERATING_SWITCH_CHANGED, [
                        'switch' => $switch->value,
                        'scope' => $scope,
                        'action' => $action,
                        'level' => $level,
                        'time' => gmdate('Y-m-d\\TH:i:s\\Z'),
                    ], Permission::OperationsSwitchesManage);
                },
                Resolve::get($c, AuditTrail::class),
                // OS-4: the deploy ceilings reach the provider worker only, so the web tier never claims to know them.
                $appEnv,
                // ED-9: automatic linking needs the shared emails first.
                static fn (OperatingSwitch $switch): bool => $switch !== OperatingSwitch::DomainMatching
                    || (new MysqlSharedEmailStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)))->all() !== [],
            );
        });
        $container->singleton(AdminOperatingSwitchesController::class, static fn (Container $c): AdminOperatingSwitchesController => new AdminOperatingSwitchesController(
            Resolve::get($c, OperatingSwitches::class),
            // THREAT-MODEL-HOSTING.md HO-94: who may buy hosting while it is on test.
            new HostingTestCustomers(
                new MysqlHostingSalesStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new SystemClock(),
                Resolve::get($c, StaffAuthorizer::class),
                static function (string $staffId, string $code, ClientContext $client) use ($c): bool {
                    $secondFactor = self::staffSecondFactor($c);

                    return $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client);
                },
                Resolve::get($c, AuditTrail::class),
            ),
        ));
        // THREAT-MODEL-IDENTITY §6.33: roles read on every request, never cached.
        $container->singleton(AccountRoles::class, static fn (Container $c): AccountRoles => new MysqlAccountRoles(Resolve::get($c, Repository::class)));
        $container->singleton(Sessions::class, static fn (Container $c): Sessions => new Sessions(
            new RedisSessionStore(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
        ));

        $container->singleton(SignInStore::class, static fn (Container $c): SignInStore => new MysqlIdentityStore(
            Resolve::get($c, Connection::class),
            Resolve::get($c, Repository::class),
        ));

        $container->singleton(SignIn::class, static function (Container $c): SignIn {
            $hasher = new Argon2idPasswordHasher();

            return new SignIn(
                Resolve::get($c, SignInStore::class),
                $hasher,
                $hasher,
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new RedisSignInThrottle(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, Sessions::class),
                Resolve::get($c, Logger::class),
                Resolve::get($c, ChallengeGate::class),
                Resolve::get($c, MfaSettings::class),
                Resolve::get($c, CompleteMfaSignIn::class),
                Resolve::get($c, AuditTrail::class),
                Resolve::get($c, SignInAlerts::class),
                Resolve::get($c, MfaResets::class),
            );
        });

        $container->singleton(MfaStore::class, static fn (Container $c): MfaStore => new MysqlMfaStore(
            Resolve::get($c, Connection::class),
            Resolve::get($c, Repository::class),
        ));

        $container->singleton(MfaSettings::class, static fn (Container $c): MfaSettings => new MfaSettings(
            Resolve::get($c, MfaStore::class),
            Resolve::get($c, SignInStore::class),
            new Argon2idPasswordHasher(),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            self::mfaCrypto($c),
            Resolve::get($c, AuditTrail::class),
            Resolve::get($c, SignInAlerts::class),
            // PV-393: the switch that may allow password-only domain changes.
            Resolve::get($c, SwitchReader::class),
        ));

        $container->singleton(CompleteMfaSignIn::class, static fn (Container $c): CompleteMfaSignIn => new CompleteMfaSignIn(
            new RedisMfaChallengeStore(Resolve::get($c, RedisClient::class)),
            Resolve::get($c, MfaStore::class),
            Resolve::get($c, SignInStore::class),
            Resolve::get($c, Sessions::class),
            new SystemClock(),
            Resolve::get($c, Logger::class),
            self::mfaCrypto($c),
            Resolve::get($c, AuditTrail::class),
            Resolve::get($c, SignInAlerts::class),
        ));

        $container->singleton(MfaController::class, static fn (Container $c): MfaController => new MfaController(
            Resolve::get($c, MfaSettings::class),
            Resolve::get($c, Sessions::class),
            Resolve::get($c, SignInStore::class),
        ));

        $container->singleton(AccountSessionsController::class, static fn (Container $c): AccountSessionsController => new AccountSessionsController(
            Resolve::get($c, Sessions::class),
            Resolve::get($c, MfaSettings::class),
            Resolve::get($c, AuditTrail::class),
            Resolve::get($c, SignInAlerts::class),
        ));

        $container->singleton(AuditLog::class, static fn (Container $c): AuditLog => new MysqlAuditLog(
            Resolve::get($c, Connection::class),
            Resolve::get($c, Repository::class),
            Resolve::get($c, TransactionManager::class),
        ));
        $container->singleton(AuditTrail::class, static fn (Container $c): AuditTrail => new AuditTrail(
            Resolve::get($c, AuditLog::class),
            new SystemClock(),
            Resolve::get($c, Logger::class),
        ));

        $container->singleton(SignInAlerts::class, static fn (Container $c): SignInAlerts => new SignInAlerts(
            new MysqlKnownDevices(Resolve::get($c, Connection::class)),
            Resolve::get($c, SignInStore::class),
            Resolve::get($c, EmailOutbox::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, Logger::class),
            Resolve::get($c, AuditTrail::class),
        ));

        // Staff roles (ACC-005, §6.16); the admin API that uses them arrives with staff sign-in.
        $container->singleton(StaffDirectory::class, static fn (Container $c): StaffDirectory => new MysqlStaffDirectory(
            Resolve::get($c, Connection::class),
            Resolve::get($c, Repository::class),
        ));
        $container->singleton(StaffAuthorizer::class, static fn (Container $c): StaffAuthorizer => new StaffAuthorizer(
            Resolve::get($c, StaffDirectory::class),
            Resolve::get($c, AuditTrail::class),
        ));
        $container->singleton(StaffRoles::class, static fn (Container $c): StaffRoles => new StaffRoles(
            Resolve::get($c, StaffDirectory::class),
            Resolve::get($c, StaffAuthorizer::class),
            Resolve::get($c, TransactionManager::class),
            new SystemClock(),
            Resolve::get($c, AuditTrail::class),
        ));

        // Staff passkeys (IAM-008, §6.17). Without ADMIN_URL the ceremonies refuse to build: staff sign-in stays off.
        $container->singleton(StaffPasskeyStore::class, static fn (Container $c): StaffPasskeyStore => new MysqlStaffPasskeyStore(
            Resolve::get($c, Connection::class),
            Resolve::get($c, Repository::class),
        ));
        $container->singleton(PasskeyCeremonies::class, static function (Container $c): PasskeyCeremonies {
            $adminUrl = Resolve::get($c, Configuration::class)->get('app.admin_url');
            if (!is_string($adminUrl) || $adminUrl === '') {
                throw new \InvalidArgumentException('ADMIN_URL must be set for staff passkeys.');
            }

            return new WebAuthnLibCeremonies($adminUrl);
        });
        $container->singleton(CeremonyStore::class, static fn (Container $c): CeremonyStore => new RedisCeremonyStore(Resolve::get($c, RedisClient::class)));
        $container->singleton(StaffInvitations::class, static fn (Container $c): StaffInvitations => new StaffInvitations(
            Resolve::get($c, StaffPasskeyStore::class),
            Resolve::get($c, StaffDirectory::class),
            Resolve::get($c, StaffAuthorizer::class),
            Resolve::get($c, TransactionManager::class),
            Resolve::get($c, EmailOutbox::class),
            new SystemClock(),
            Resolve::get($c, AuditTrail::class),
        ));
        // Staff sign-in with password + authenticator + emailed code; passkeys optional (§6.20).
        $container->singleton(StaffCredentialStore::class, static fn (Container $c): StaffCredentialStore => new MysqlStaffCredentialStore(
            Resolve::get($c, Connection::class),
            Resolve::get($c, Repository::class),
        ));
        $container->singleton(StaffSecondFactor::class, static function (Container $c): StaffSecondFactor {
            $crypto = self::mfaCrypto($c) ?? throw new \InvalidArgumentException('MFA keys must be set for staff sign-in codes.');

            $credentials = Resolve::get($c, StaffCredentialStore::class);

            // §6.28: a recovery code used at step-up is audited and emailed to the member.
            // §6.29: a passkey step-up token is accepted once, for the member it was issued to.
            return new StaffSecondFactor($credentials, $crypto, new SystemClock(), new StaffRecoveryCodeAlerts(
                $credentials,
                Resolve::get($c, AuditTrail::class),
                Resolve::get($c, EmailOutbox::class),
                new SystemClock(),
                Resolve::get($c, Logger::class),
            ), new StaffStepUpTokens(Resolve::get($c, CeremonyStore::class)));
        });
        $container->singleton(StaffCodeSignIn::class, static function (Container $c): StaffCodeSignIn {
            $hasher = new Argon2idPasswordHasher();

            return new StaffCodeSignIn(
                Resolve::get($c, StaffCredentialStore::class),
                $hasher,
                $hasher,
                self::staffSecondFactor($c),
                new RedisCeremonyStore(Resolve::get($c, RedisClient::class), 'pc:staff:step:'),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, EmailOutbox::class),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                Resolve::get($c, Logger::class),
            );
        });
        $container->singleton(StaffSignInSetup::class, static fn (Container $c): StaffSignInSetup => new StaffSignInSetup(
            Resolve::get($c, StaffCredentialStore::class),
            Resolve::get($c, StaffPasskeyStore::class),
            self::mfaCrypto($c),
            new Argon2idPasswordHasher(),
            self::breachedPasswordCheck($c),
            Resolve::get($c, TransactionManager::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, AuditTrail::class),
            Resolve::get($c, StaffDirectory::class),
            Resolve::get($c, EmailOutbox::class),
            Resolve::get($c, Logger::class),
        ));
        $container->singleton(StaffPasskeyRegistration::class, static fn (Container $c): StaffPasskeyRegistration => new StaffPasskeyRegistration(
            Resolve::get($c, StaffPasskeyStore::class),
            Resolve::get($c, PasskeyCeremonies::class),
            Resolve::get($c, CeremonyStore::class),
            self::staffSecondFactor($c),
            Resolve::get($c, TransactionManager::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, AuditTrail::class),
        ));
        $container->singleton(StaffPasskeySignIn::class, static fn (Container $c): StaffPasskeySignIn => new StaffPasskeySignIn(
            Resolve::get($c, StaffPasskeyStore::class),
            Resolve::get($c, PasskeyCeremonies::class),
            Resolve::get($c, CeremonyStore::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, AuditTrail::class),
            Resolve::get($c, Logger::class),
        ));

        $container->singleton(StaffSessions::class, static fn (Container $c): StaffSessions => new StaffSessions(
            new RedisStaffSessionStore(Resolve::get($c, RedisClient::class)),
            Resolve::get($c, StaffDirectory::class),
            new SystemClock(),
        ));
        $container->singleton(AdminGate::class, static fn (Container $c): AdminGate => new AdminGate(
            Resolve::get($c, StaffSessions::class),
            Resolve::get($c, StaffAuthorizer::class),
            Resolve::get($c, StaffDirectory::class),
        ));
        $container->singleton(AdminAuthController::class, static fn (Container $c): AdminAuthController => new AdminAuthController(
            Resolve::get($c, StaffPasskeySignIn::class),
            Resolve::get($c, StaffSessions::class),
            Resolve::get($c, StaffDirectory::class),
            Resolve::get($c, AuditTrail::class),
            Resolve::get($c, StaffCredentialStore::class),
            Resolve::get($c, StaffPasskeyStore::class),
        ));
        $container->singleton(AdminEnrolmentController::class, static fn (Container $c): AdminEnrolmentController => new AdminEnrolmentController(
            Resolve::get($c, StaffSignInSetup::class),
        ));
        $container->singleton(AdminCodeSignInController::class, static fn (Container $c): AdminCodeSignInController => new AdminCodeSignInController(
            Resolve::get($c, StaffCodeSignIn::class),
            Resolve::get($c, StaffSessions::class),
        ));
        $container->singleton(AdminAccountController::class, static fn (Container $c): AdminAccountController => new AdminAccountController(
            Resolve::get($c, StaffSignInSetup::class),
            Resolve::get($c, StaffPasskeyRegistration::class),
            // §6.28: the member's own recovery codes: codes left, and a new set with password and a current code.
            new StaffRecoveryCodes(
                Resolve::get($c, StaffCredentialStore::class),
                self::mfaCrypto($c),
                self::staffSecondFactor($c),
                new Argon2idPasswordHasher(),
                Resolve::get($c, TransactionManager::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
                new StaffRecoveryCodeAlerts(
                    Resolve::get($c, StaffCredentialStore::class),
                    Resolve::get($c, AuditTrail::class),
                    Resolve::get($c, EmailOutbox::class),
                    new SystemClock(),
                    Resolve::get($c, Logger::class),
                ),
            ),
            Resolve::get($c, StaffPasskeyStepUp::class),
        ));
        // §6.29: a passkey in place of the authenticator code at step-up.
        $container->singleton(StaffPasskeyStepUp::class, static fn (Container $c): StaffPasskeyStepUp => new StaffPasskeyStepUp(
            Resolve::get($c, StaffPasskeyStore::class),
            Resolve::get($c, PasskeyCeremonies::class),
            Resolve::get($c, CeremonyStore::class),
            new StaffStepUpTokens(Resolve::get($c, CeremonyStore::class)),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, AuditTrail::class),
            Resolve::get($c, Logger::class),
        ));
        // Staff session list and sign-out (§6.25): a fresh authenticator code for every change.
        $container->singleton(AdminSessionsController::class, static fn (Container $c): AdminSessionsController => new AdminSessionsController(new StaffSessionControl(
            Resolve::get($c, StaffSessions::class),
            Resolve::get($c, StaffAuthorizer::class),
            Resolve::get($c, StaffDirectory::class),
            self::staffSecondFactor($c),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            Resolve::get($c, EmailOutbox::class),
            new SystemClock(),
            Resolve::get($c, AuditTrail::class),
            Resolve::get($c, Logger::class),
        )));
        $container->singleton(AdminStaffController::class, static fn (Container $c): AdminStaffController => new AdminStaffController(
            Resolve::get($c, StaffDirectory::class),
            Resolve::get($c, StaffInvitations::class),
            // §6.31: every role change from the Staff page needs a fresh code.
            new StaffRoleChanges(
                Resolve::get($c, StaffRoles::class),
                Resolve::get($c, StaffAuthorizer::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                static function (string $staffId, string $code, ClientContext $client) use ($c): bool {
                    $secondFactor = self::staffSecondFactor($c);

                    return $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client);
                },
                Resolve::get($c, AuditTrail::class),
            ),
            new StaffInvitationResender(
                Resolve::get($c, StaffPasskeyStore::class),
                Resolve::get($c, StaffAuthorizer::class),
                Resolve::get($c, TransactionManager::class),
                Resolve::get($c, EmailOutbox::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ),
            new StaffInvitationCanceller(
                Resolve::get($c, StaffPasskeyStore::class),
                Resolve::get($c, StaffDirectory::class),
                Resolve::get($c, StaffAuthorizer::class),
                Resolve::get($c, TransactionManager::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ),
            new StaffSignInResetByAdmin(
                new StaffSignInReset(
                    Resolve::get($c, StaffPasskeyStore::class),
                    Resolve::get($c, StaffCredentialStore::class),
                    Resolve::get($c, StaffSessions::class),
                    Resolve::get($c, TransactionManager::class),
                    Resolve::get($c, EmailOutbox::class),
                    new SystemClock(),
                    Resolve::get($c, AuditTrail::class),
                ),
                Resolve::get($c, StaffAuthorizer::class),
                Resolve::get($c, StaffDirectory::class),
                static function (string $staffId, string $code, ClientContext $client) use ($c): bool {
                    $secondFactor = self::staffSecondFactor($c);

                    return $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client);
                },
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new StaffManagerAlerts(Resolve::get($c, StaffDirectory::class), Resolve::get($c, EmailOutbox::class), Resolve::get($c, Logger::class)),
                Resolve::get($c, AuditTrail::class),
            ),
        ));
        // Provider connections (THREAT-MODEL-PROVIDER-CONNECTIONS.md): the web tier gets the
        // intake PUBLIC key only, so it can seal a credential but never open one (PC-1).
        $container->singleton(ProviderConnections::class, static function (Container $c): ProviderConnections {
            $publicKey = getenv('CREDENTIAL_INTAKE_PUBLIC_KEY');
            $env = Resolve::get($c, Configuration::class)->get('app.env');
            // PY-3: gateway keys are sealed to the payments intake key, which only the payments worker opens.
            $paymentsKey = getenv('PAYMENTS_INTAKE_PUBLIC_KEY');

            return new ProviderConnections(
                ProviderConnection::environmentFor(is_string($env) ? $env : ''),
                Resolve::get($c, StaffAuthorizer::class),
                self::staffSecondFactor($c),
                is_string($publicKey) && $publicKey !== '' ? SealedBox::forSealing($publicKey) : null,
                new MysqlCredentialIntake(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                new MysqlProviderCredentialStatus(Resolve::get($c, Repository::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                is_string($paymentsKey) && $paymentsKey !== '' ? SealedBox::forSealing($paymentsKey, 'PAYMENTS_INTAKE') : null,
                // THREAT-MODEL-HOSTING.md HO-77: servers have tokens in production only.
                $env === 'production' ? new MysqlHostingServerStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)) : null,
            );
        });
        $container->singleton(AdminProviderConnectionsController::class, static fn (Container $c): AdminProviderConnectionsController => new AdminProviderConnectionsController(
            Resolve::get($c, ProviderConnections::class),
        ));
        // Domain costs (DR-12, DR-13, NC-9): per registrar, the web tier reads snapshots and queues "Sync now"; it never calls a registrar.
        $container->singleton(AdminDomainCostsController::class, static function (Container $c): AdminDomainCostsController {
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $store = new MysqlDomainCostStore($connection, $repository, Resolve::get($c, TransactionManager::class));
            $requests = new MysqlProviderSyncRequests($connection, $repository);
            $authorizer = Resolve::get($c, StaffAuthorizer::class);
            $audit = Resolve::get($c, AuditTrail::class);

            return new AdminDomainCostsController([
                DomainNameApiClient::PROVIDER => new DomainCostAdmin(
                    DomainNameApiClient::PROVIDER,
                    getenv('DOMAINNAMEAPI_ENVIRONMENT') === 'ote' ? 'ote' : 'live',
                    $authorizer,
                    $store,
                    $requests,
                    new SystemClock(),
                    $audit,
                    new RegistrarCheckHealth(Resolve::get($c, RedisClient::class)),
                ),
                NamecheapClient::PROVIDER => new DomainCostAdmin(
                    NamecheapClient::PROVIDER,
                    getenv('NAMECHEAP_ENVIRONMENT') === 'sandbox' ? 'sandbox' : 'live',
                    $authorizer,
                    $store,
                    $requests,
                    new SystemClock(),
                    $audit,
                ),
                DynadotClient::PROVIDER => new DomainCostAdmin(
                    DynadotClient::PROVIDER,
                    getenv('DYNADOT_ENVIRONMENT') === 'sandbox' ? 'sandbox' : 'live',
                    $authorizer,
                    $store,
                    $requests,
                    new SystemClock(),
                    $audit,
                ),
                // GO-11: shown and synced here; not yet used to choose a registrar (GO-4).
                Go54Client::PROVIDER => new DomainCostAdmin(
                    Go54Client::PROVIDER,
                    Go54Client::ENVIRONMENT,
                    $authorizer,
                    $store,
                    $requests,
                    new SystemClock(),
                    $audit,
                ),
                // SP-10, SP-11: Spaceship is an ordinary registrar tab with its synced list.
                SpaceshipClient::PROVIDER => new DomainCostAdmin(
                    SpaceshipClient::PROVIDER,
                    SpaceshipClient::ENVIRONMENT,
                    $authorizer,
                    $store,
                    $requests,
                    new SystemClock(),
                    $audit,
                ),
            ]);
        });

        // Domain extensions (DX-2 to DX-13): registrar choice and selling prices from stored snapshots; never calls a registrar.
        $container->singleton(AdminDomainExtensionsController::class, static function (Container $c): AdminDomainExtensionsController {
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $secondFactor = self::staffSecondFactor($c);

            return new AdminDomainExtensionsController(new ExtensionsAdmin(
                [
                    DomainNameApiClient::PROVIDER => getenv('DOMAINNAMEAPI_ENVIRONMENT') === 'ote' ? 'ote' : 'live',
                    NamecheapClient::PROVIDER => getenv('NAMECHEAP_ENVIRONMENT') === 'sandbox' ? 'sandbox' : 'live',
                    DynadotClient::PROVIDER => getenv('DYNADOT_ENVIRONMENT') === 'sandbox' ? 'sandbox' : 'live',
                    // GO-12: go54 bills in NGN; its costs compare in USD with the accepted rate set.
                    Go54Client::PROVIDER => Go54Client::ENVIRONMENT,
                    // SP-10: the Spaceship price list has no sandbox.
                    SpaceshipClient::PROVIDER => SpaceshipClient::ENVIRONMENT,
                ],
                Resolve::get($c, StaffAuthorizer::class),
                new MysqlDomainCostStore($connection, $repository, Resolve::get($c, TransactionManager::class)),
                new MysqlExtensionSettingsStore($connection, $repository),
                Resolve::get($c, FxRateStore::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                Resolve::get($c, OrderLevels::class),
            ));
        });

        // Catalogue settings export and import (DX-15): pricing, extensions, search and lookups in one file.
        $container->singleton(AdminCatalogueSettingsController::class, static function (Container $c): AdminCatalogueSettingsController {
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $secondFactor = self::staffSecondFactor($c);
            $extensionsController = Resolve::get($c, AdminDomainExtensionsController::class);

            return new AdminCatalogueSettingsController(new CatalogueSettingsTransfer(
                Resolve::get($c, StaffAuthorizer::class),
                new MysqlExtensionSettingsStore($connection, $repository),
                new MysqlDomainSearchSettingsStore($connection, $repository),
                $extensionsController->admin(),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ));
        });

        // Domain search (DS-21 to DS-23): search extensions, name ideas and per-extension lookups.
        $container->singleton(AdminDomainSearchController::class, static function (Container $c): AdminDomainSearchController {
            $secondFactor = self::staffSecondFactor($c);

            $settings = new MysqlDomainSearchSettingsStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class));
            $redis = Resolve::get($c, RedisClient::class);

            return new AdminDomainSearchController(
                new DomainSearchAdmin(
                    Resolve::get($c, StaffAuthorizer::class),
                    $settings,
                    Resolve::get($c, ExtensionQuotes::class),
                    new RedisRateLimiter($redis),
                    static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client),
                    new SystemClock(),
                    Resolve::get($c, AuditTrail::class),
                ),
                // Test a lookup (DS-28): queued for the provider worker; the web tier opens no port 43 and no registrar key.
                new DomainLookupTest(
                    Resolve::get($c, StaffAuthorizer::class),
                    Resolve::get($c, ExtensionQuotes::class),
                    $settings,
                    $redis,
                    new RedisRateLimiter($redis),
                    Resolve::get($c, AuditTrail::class),
                ),
                new LookupCoverage(
                    Resolve::get($c, StaffAuthorizer::class),
                    Resolve::get($c, ExtensionQuotes::class),
                    $settings,
                    CommerceProvider::rdapDirectory($redis),
                    $redis,
                    new LookupHealth($redis),
                    new RegistrarCheckHealth($redis),
                    new SystemClock(),
                    DomainNameApiClient::PROVIDER,
                ),
            );
        });

        // Tax rates (CD-28): a change adds a row from now or a future date; needs catalogue.manage and a fresh code.
        $container->singleton(AdminTaxRatesController::class, static function (Container $c): AdminTaxRatesController {
            $secondFactor = self::staffSecondFactor($c);

            return new AdminTaxRatesController(new TaxRatesAdmin(
                Resolve::get($c, StaffAuthorizer::class),
                new MysqlTaxRateStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ));
        });

        // Hosting plans and servers (THREAT-MODEL-HOSTING.md HO-1 to HO-4): the web tier reads and writes our database only, never a server.
        $container->singleton(AdminHostingController::class, static function (Container $c): AdminHostingController {
            $secondFactor = self::staffSecondFactor($c);
            $configuration = Resolve::get($c, Configuration::class);
            $suffix = $configuration->get('app.hosting_server_suffix');
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $transactions = Resolve::get($c, TransactionManager::class);
            $servers = new MysqlHostingServerStore($connection, $repository, $transactions);
            $plans = new MysqlHostingPlanStore($connection, $repository, $transactions, Resolve::get($c, CatalogueStore::class));
            $audit = Resolve::get($c, AuditTrail::class);
            $stepUp = new HostingStepUp(
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client),
                $audit,
            );
            $authorizer = Resolve::get($c, StaffAuthorizer::class);

            return new AdminHostingController(
                new HostingPlansAdmin($authorizer, $plans, $servers, $stepUp, new SystemClock(), $audit),
                new HostingServersAdmin($authorizer, $servers, $plans, $stepUp, new SystemClock(), $audit, is_string($suffix) ? $suffix : '', $configuration->get('app.env') !== 'production', new MysqlProviderCredentialStatus($repository)),
                new HostingServicesAdmin($authorizer, new MysqlHostingServiceStore($connection, $repository, $transactions), new MysqlHostingSuspensionStore($connection, $repository, $transactions), new MysqlHostingClosureStore($connection, $repository, $transactions), $stepUp, new SystemClock(), $audit, Resolve::get($c, EmailOutbox::class)),
                new HostingDeletionsAdmin($authorizer, new MysqlHostingDeletionStore($connection, $repository, $transactions), $stepUp, new MysqlNamedLock($repository), new SystemClock(), $audit, Resolve::get($c, SwitchReader::class)),
            );
        });

        // Existing domains (THREAT-MODEL-EXISTING-DOMAINS.md ED-17): reads our rows and leaves requests for the worker.
        $container->singleton(AdminExistingDomainsController::class, static function (Container $c): AdminExistingDomainsController {
            $authorizer = Resolve::get($c, StaffAuthorizer::class);
            $assignments = new MysqlDomainAssignmentStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class));
            $limiter = new RedisRateLimiter(Resolve::get($c, RedisClient::class));
            $audit = Resolve::get($c, AuditTrail::class);
            $shared = new MysqlSharedEmailStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class));

            $renewals = new MysqlRenewalGuardStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class));
            $verifyCode = static function (string $staffId, string $code, ClientContext $client) use ($c): bool {
                $secondFactor = self::staffSecondFactor($c);

                return $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client);
            };

            return new AdminExistingDomainsController(
                new ExistingDomainsAdmin(
                    $authorizer,
                    new MysqlExistingDomainStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                    $assignments,
                    $limiter,
                    $audit,
                    new SystemClock(),
                    Resolve::get($c, Configuration::class)->get('app.env') !== 'production',
                    $shared,
                    $renewals,
                ),
                new DomainAssignments(
                    $authorizer,
                    $assignments,
                    $limiter,
                    $verifyCode,
                    Resolve::get($c, EmailOutbox::class),
                    $audit,
                    new SystemClock(),
                    $shared,
                ),
                new RenewalGuardAdmin($authorizer, $renewals, $limiter, $verifyCode, $audit, new SystemClock()),
            );
        });

        // Payment processing fee (payments PY-20, PT-28): catalogue.manage and a fresh code to change; audited.
        $container->singleton(AdminPaymentFeesController::class, static function (Container $c): AdminPaymentFeesController {
            $secondFactor = self::staffSecondFactor($c);

            return new AdminPaymentFeesController(new PaymentFeesAdmin(
                Resolve::get($c, StaffAuthorizer::class),
                new MysqlPaymentFeeSettingsStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ));
        });

        // Seller details on invoices (payments PD-10): manage plus a fresh code to change; audited.
        $container->singleton(AdminSellerDetailsController::class, static function (Container $c): AdminSellerDetailsController {
            $secondFactor = self::staffSecondFactor($c);

            return new AdminSellerDetailsController(new SellerDetailsAdmin(
                Resolve::get($c, StaffAuthorizer::class),
                new MysqlSellerDetailsStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ));
        });

        // Refunds (payments PY-22 to PY-26): four-eyes above the threshold, a fresh code for every request and decision; audited and emailed.
        $container->singleton(AdminRefundsController::class, static function (Container $c): AdminRefundsController {
            $secondFactor = self::staffSecondFactor($c);
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $transactions = Resolve::get($c, TransactionManager::class);

            return new AdminRefundsController(new Refunds(
                Resolve::get($c, StaffAuthorizer::class),
                new MysqlRefundStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                Resolve::get($c, StaffDirectory::class),
                Resolve::get($c, EmailOutbox::class),
                Resolve::get($c, Logger::class),
            ));
        });

        // Payments TF-10, TF-11: a customer's credit and top-ups for Billing, and a hold on it.
        $container->singleton(AdminCustomerCreditController::class, static function (Container $c): AdminCustomerCreditController {
            $secondFactor = self::staffSecondFactor($c);

            return new AdminCustomerCreditController(new StaffCustomerCredit(
                Resolve::get($c, StaffAuthorizer::class),
                new MysqlCustomerCreditStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                Resolve::get($c, StaffDirectory::class),
                Resolve::get($c, EmailOutbox::class),
                Resolve::get($c, Logger::class),
            ));
        });

        // Payments §22: manual bank credit, two members of staff for every credit and every reversal.
        $container->singleton(AdminManualCreditsController::class, static function (Container $c): AdminManualCreditsController {
            $secondFactor = self::staffSecondFactor($c);
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $transactions = Resolve::get($c, TransactionManager::class);

            return new AdminManualCreditsController(new ManualBankCredits(
                Resolve::get($c, StaffAuthorizer::class),
                new MysqlManualCreditStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions)),
                Resolve::get($c, SwitchReader::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                Resolve::get($c, StaffDirectory::class),
                Resolve::get($c, EmailOutbox::class),
                Resolve::get($c, Logger::class),
            ));
        });

        // Payments §14: staff cancel an unpaid order (SC-1 to SC-3): the customer's rules, a fresh code, a fixed reason, audited, the owner emailed.
        $container->singleton(AdminOrderCancelController::class, static function (Container $c): AdminOrderCancelController {
            $secondFactor = self::staffSecondFactor($c);
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $transactions = Resolve::get($c, TransactionManager::class);

            return new AdminOrderCancelController(new StaffOrderCancellation(
                Resolve::get($c, StaffAuthorizer::class),
                new MysqlInvoiceExpiryStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                Resolve::get($c, EmailOutbox::class),
                Resolve::get($c, Logger::class),
            ));
        });

        // Provisioning §4.2 (PV-25 to PV-31): staff act on a job that needs staff; only the job row changes, the worker runs it.
        $container->singleton(AdminProvisioningJobsController::class, static function (Container $c): AdminProvisioningJobsController {
            $secondFactor = self::staffSecondFactor($c);
            $store = new MysqlProvisioningJobStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class));
            $limiter = new RedisRateLimiter(Resolve::get($c, RedisClient::class));
            $verify = static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client);

            return new AdminProvisioningJobsController(
                new StaffJobActions(Resolve::get($c, StaffAuthorizer::class), $store, $limiter, $verify, new SystemClock(), Resolve::get($c, AuditTrail::class)),
                // PV-60 to PV-64: release an order held for fraud review, under the same permission and code rules.
                new FraudRelease(Resolve::get($c, StaffAuthorizer::class), $store, $limiter, $verify, new SystemClock(), Resolve::get($c, AuditTrail::class)),
                // PV-123: a registered domain to private, under the same permission and code rules.
                new StaffDomainPrivacy(
                    new MysqlDomainPrivacyStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                    Resolve::get($c, StaffAuthorizer::class),
                    $limiter,
                    $verify,
                    new SystemClock(),
                    Resolve::get($c, AuditTrail::class),
                ),
                // PV-336 to PV-338: abuse holds, under service.suspend.abuse with the member's own fresh code.
                new DomainAbuseHolds(
                    new MysqlDomainAbuseHoldStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
                    Resolve::get($c, StaffAuthorizer::class),
                    $limiter,
                    $verify,
                    new SystemClock(),
                    Resolve::get($c, AuditTrail::class),
                    Resolve::get($c, EmailOutbox::class),
                    Resolve::get($c, Logger::class),
                ),
            );
        });

        // Support tickets (THREAT-MODEL-SUPPORT.md): the customer's side is never given the store that reads internal notes (SU-4).
        $container->singleton(SupportController::class, static function (Container $c): SupportController {
            $tickets = new MysqlSupportTicketStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class));

            return new SupportController(new SupportTickets(
                $tickets,
                new SupportEmails($tickets, Resolve::get($c, StaffDirectory::class), Resolve::get($c, EmailOutbox::class)),
                Resolve::get($c, TransactionManager::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ), Resolve::get($c, Sessions::class));
        });
        // Nightly reconciliation (THREAT-MODEL-RECONCILIATION.md): this page only reads what the workers wrote.
        $container->singleton(AdminReconciliationController::class, static fn (Container $c): AdminReconciliationController => new AdminReconciliationController(new ReconciliationAdmin(
            new MysqlReconciliationStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
            Resolve::get($c, StaffAuthorizer::class),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            new SystemClock(),
            Resolve::get($c, AuditTrail::class),
        )));
        $container->singleton(AdminSupportController::class, static function (Container $c): AdminSupportController {
            [$connection, $repository, $directory] = [Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, StaffDirectory::class)];
            $tickets = new MysqlSupportTicketStore($connection, $repository);

            return new AdminSupportController(new StaffSupportTickets(
                $tickets,
                new MysqlStaffSupportStore($connection, $repository),
                new SupportEmails($tickets, $directory, Resolve::get($c, EmailOutbox::class)),
                $directory,
                Resolve::get($c, StaffAuthorizer::class),
                Resolve::get($c, TransactionManager::class),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ));
        });

        // Abuse reports (THREAT-MODEL-ABUSE-REPORTS.md): the public form, and the staff page.
        $container->singleton(AbuseReportController::class, static function (Container $c): AbuseReportController {
            $limiter = new RedisRateLimiter(Resolve::get($c, RedisClient::class));

            return new AbuseReportController(new AbuseReports(
                new MysqlAbuseReportStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new AbuseEmails(Resolve::get($c, StaffDirectory::class), Resolve::get($c, EmailOutbox::class), $limiter),
                Resolve::get($c, SwitchReader::class),
                Resolve::get($c, ChallengeGate::class),
                Resolve::get($c, TransactionManager::class),
                $limiter,
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ));
        });
        $container->singleton(AdminAbuseReportsController::class, static function (Container $c): AdminAbuseReportsController {
            $limiter = new RedisRateLimiter(Resolve::get($c, RedisClient::class));

            return new AdminAbuseReportsController(new StaffAbuseReports(
                new MysqlAbuseReportStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
                new AbuseEmails(Resolve::get($c, StaffDirectory::class), Resolve::get($c, EmailOutbox::class), $limiter),
                Resolve::get($c, StaffAuthorizer::class),
                Resolve::get($c, TransactionManager::class),
                $limiter,
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ));
        });

        // Customer DNS (PV-359 to PV-365): read by exact name; "Send again" only queues the change, the provider worker sends it.
        $container->singleton(AdminCustomerDnsController::class, static function (Container $c): AdminCustomerDnsController {
            $secondFactor = self::staffSecondFactor($c);
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $transactions = Resolve::get($c, TransactionManager::class);
            $domains = new MysqlDomainPrivacyStore($connection, $repository, $transactions);
            $outside = new MysqlOutsideDomainStore($connection, $repository, $transactions);
            $limiter = new RedisRateLimiter(Resolve::get($c, RedisClient::class));
            $verify = static fn (string $staffId, string $code, ClientContext $client): bool => $secondFactor !== null && $secondFactor->verifyStepUp($staffId, $code, $client);

            return new AdminCustomerDnsController(new StaffDomainDns(
                new MysqlStaffDnsStore($connection, $repository, $transactions, $domains, $outside),
                new MysqlDnsZoneStore($connection, $repository, $transactions, $domains, $outside),
                $domains,
                Resolve::get($c, StaffAuthorizer::class),
                $limiter,
                $verify,
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
                $outside,
            ), new StaffOutsideDomains($outside, Resolve::get($c, StaffAuthorizer::class), $limiter, $verify, new SystemClock(), Resolve::get($c, AuditTrail::class)));
        });

        // Payments §13.3: "Check the gateway for refunds" only makes the check due (the worker calls the gateway, ER-7); webhooks received per gateway (ER-9).
        $container->singleton(AdminGatewayChecksController::class, static function (Container $c): AdminGatewayChecksController {
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $url = Resolve::get($c, Configuration::class)->get('app.url');

            return new AdminGatewayChecksController(
                new ExternalRefundCheckRequests(
                    new MysqlExternalRefundStore($connection, $repository),
                    Resolve::get($c, StaffAuthorizer::class),
                    new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                    Resolve::get($c, AuditTrail::class),
                    new SystemClock(),
                ),
                new GatewayWebhookStatus(new MysqlWebhookStatusStore($connection, $repository), Resolve::get($c, StaffAuthorizer::class), is_string($url) ? $url : ''),
            );
        });

        // Orders screen (payments PY-21): read-only, customer.view; searches and views audited.
        $container->singleton(AdminOrdersController::class, static function (Container $c): AdminOrdersController {
            return new AdminOrdersController(new AdminOrders(
                Resolve::get($c, StaffAuthorizer::class),
                new MysqlAdminOrderSearch(Resolve::get($c, Repository::class)),
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
                new MysqlDomainPrivacyStore(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class), Resolve::get($c, TransactionManager::class)),
            ), Resolve::get($c, InvoicePdfs::class));
        });

        // Identity §6.38: the customer count on the staff Overview (counts only, reports.view).
        $container->singleton(AdminCustomerCountsController::class, static fn (Container $c): AdminCustomerCountsController => new AdminCustomerCountsController(new CustomerCounts(
            Resolve::get($c, StaffAuthorizer::class),
            new MysqlCustomerCountSource(Resolve::get($c, Repository::class)),
            new SystemClock(),
        )));

        // Identity §6.39: the counts beside menu pages (numbers only, for the pages the member may act on).
        $container->singleton(AdminAttentionCountsController::class, static fn (Container $c): AdminAttentionCountsController => new AdminAttentionCountsController(new AttentionCounts(
            Resolve::get($c, StaffDirectory::class),
            new MysqlAttentionCountSource(Resolve::get($c, Repository::class)),
            new SystemClock(),
        )));

        // Service status (THREAT-MODEL-SERVICE-STATUS.md SS-5 to SS-7): reads real-call outcomes; Check now is queued for the provider worker.
        $container->singleton(AdminServiceStatusController::class, static function (Container $c): AdminServiceStatusController {
            $redis = Resolve::get($c, RedisClient::class);

            return new AdminServiceStatusController(new ServiceStatus(
                Resolve::get($c, StaffAuthorizer::class),
                RedisServiceCallLog::on($redis),
                $redis,
                new RedisRateLimiter($redis),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
            ));
        });

        // go54 API check (GO-10): the web tier reads results and queues checks; it never calls go54.
        $container->singleton(AdminGo54ApiCheckController::class, static function (Container $c): AdminGo54ApiCheckController {
            $connection = Resolve::get($c, Connection::class);
            $repository = Resolve::get($c, Repository::class);
            $env = Resolve::get($c, Configuration::class)->get('app.env');

            return new AdminGo54ApiCheckController(new RegistrarApiCheckAdmin(
                ProviderConnection::Go54->value,
                ProviderConnection::Go54->credentialId(ProviderConnection::environmentFor(is_string($env) ? $env : '')),
                Resolve::get($c, StaffAuthorizer::class),
                new MysqlApiCheckStore($connection, $repository, Resolve::get($c, TransactionManager::class)),
                new MysqlProviderSyncRequests($connection, $repository),
                new MysqlProviderCredentialStatus($repository),
                new SystemClock(),
                Resolve::get($c, AuditTrail::class),
            ));
        });

        // Audit log page (§6.24): read-only search; every look is itself audited.
        $container->singleton(AdminAuditLogController::class, static function (Container $c): AdminAuditLogController {
            $log = Resolve::get($c, AuditLog::class);
            \assert($log instanceof AuditLogSearch);

            return new AdminAuditLogController(new AuditLogViewer(
                Resolve::get($c, StaffAuthorizer::class),
                $log,
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
            ));
        });

        // Email delivery reports (email E-15): webhook receivers on the web tier, and the staff view.
        $container->singleton(EmailWebhookController::class, static function (Container $c): EmailWebhookController {
            $events = new MysqlEmailDeliveryEvents(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class));

            return new EmailWebhookController(new DeliveryReports(
                DeliveryReportSources::fromEnvironment(static fn (string $name): string|false => getenv($name)),
                $events,
                new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
                Resolve::get($c, AuditTrail::class),
                new SystemClock(),
                Resolve::get($c, Logger::class),
            ));
        });
        $container->singleton(AdminEmailDeliveriesController::class, static fn (Container $c): AdminEmailDeliveriesController => new AdminEmailDeliveriesController(new EmailDeliveryViewer(
            Resolve::get($c, StaffAuthorizer::class),
            new MysqlEmailDeliveryEvents(Resolve::get($c, Connection::class), Resolve::get($c, Repository::class)),
            new RedisRateLimiter(Resolve::get($c, RedisClient::class)),
            Resolve::get($c, AuditTrail::class),
        )));

        $container->singleton(HumanVerification::class, static fn (Container $c): HumanVerification => self::humanVerification($c));
        $container->singleton(ChallengeGate::class, static fn (Container $c): ChallengeGate => new ChallengeGate(Resolve::get($c, HumanVerification::class)));
        $container->singleton(ChallengeController::class, static function (Container $c): ChallengeController {
            $key = Resolve::get($c, Configuration::class)->get('identity.turnstile_site_key');

            return new ChallengeController(Resolve::get($c, HumanVerification::class)->enabled() && is_string($key) ? $key : null);
        });
    }

    /**
     * §6.13: MFA keys come from the process environment at use (never the
     * config cache, DP-4). None set = MFA unavailable; production refuses that.
     */
    private static function mfaCrypto(Container $c): ?MfaCrypto
    {
        $ring = KeyRing::fromNamedProcessEnvironment('MFA_SECRET_KEYS', 'MFA_SECRET_ACTIVE_KEY');
        $recovery = getenv('MFA_RECOVERY_KEY');
        $recovery = is_string($recovery) ? $recovery : '';
        if ($ring === null && $recovery === '') {
            if (Resolve::get($c, Configuration::class)->get('app.env') === 'production') {
                throw new \InvalidArgumentException('MFA_SECRET_KEYS, MFA_SECRET_ACTIVE_KEY and MFA_RECOVERY_KEY are required in production.');
            }

            return null;
        }
        $recoveryKey = base64_decode($recovery, true);
        if ($ring === null || $recoveryKey === false) {
            throw new \InvalidArgumentException('MFA_SECRET_KEYS, MFA_SECRET_ACTIVE_KEY and MFA_RECOVERY_KEY must all be set and well-formed.');
        }

        return new MfaCrypto(new SecretCipher($ring), new RecoveryCodes($recoveryKey));
    }

    /** §6.20: null without MFA keys, so staff code sign-in answers "unavailable" instead of failing to build. */
    private static function staffSecondFactor(Container $c): ?StaffSecondFactor
    {
        return self::mfaCrypto($c) === null ? null : Resolve::get($c, StaffSecondFactor::class);
    }

    /** §6.12: Turnstile when both keys are set; off otherwise, never in production. */
    private static function humanVerification(Container $c): HumanVerification
    {
        $config = Resolve::get($c, Configuration::class);
        $site = $config->get('identity.turnstile_site_key');
        $secret = $config->get('identity.turnstile_secret_key');
        $site = is_string($site) ? $site : '';
        $secret = is_string($secret) ? $secret : '';
        if ($site === '' && $secret === '') {
            if ($config->get('app.env') === 'production') {
                throw new \InvalidArgumentException('TURNSTILE_SITE_KEY and TURNSTILE_SECRET_KEY are required in production.');
            }

            return new DisabledHumanVerification();
        }
        if ($site === '' || $secret === '' || preg_match('/^[A-Za-z0-9_-]{8,128}$/', $site) !== 1) {
            throw new \InvalidArgumentException('TURNSTILE_SITE_KEY and TURNSTILE_SECRET_KEY must both be set and well-formed.');
        }
        $url = $config->get('app.url');
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
        if (!is_string($host) || $host === '') {
            throw new \InvalidArgumentException('APP_URL must be an absolute URL for Turnstile hostname checks.');
        }

        return new TurnstileVerification(
            (new RedisServiceCallLog(static fn (): RedisClient => Resolve::get($c, RedisClient::class)))->watch(
                new ProviderHttpClient([TurnstileVerification::endpoint()], connectTimeoutMs: 2_000, totalTimeoutMs: 4_000, maxResponseBytes: 16_384),
                [[TurnstileVerification::endpoint(), MonitoredService::Turnstile]],
            ),
            $secret,
            strtolower($host),
            Resolve::get($c, Logger::class),
        );
    }

    private static function breachedPasswordCheck(Container $c): BreachedPasswordCheck
    {
        $config = Resolve::get($c, Configuration::class);
        $mode = $config->get('identity.breached_password_check');
        if ($mode === 'off') {
            if ($config->get('app.env') === 'production') {
                throw new \InvalidArgumentException('BREACHED_PASSWORD_CHECK=off is not allowed in production.');
            }

            return new DisabledBreachedPasswordCheck();
        }
        if ($mode !== 'pwnedpasswords') {
            throw new \InvalidArgumentException('BREACHED_PASSWORD_CHECK must be "pwnedpasswords" or "off".');
        }

        return new PwnedPasswordsRangeCheck(
            // Short timeouts: the check must never make sign-up slow (T-06 fails open).
            (new RedisServiceCallLog(static fn (): RedisClient => Resolve::get($c, RedisClient::class)))->watch(
                new ProviderHttpClient([PwnedPasswordsRangeCheck::endpoint()], connectTimeoutMs: 2_000, totalTimeoutMs: 4_000, maxResponseBytes: 262_144),
                [[PwnedPasswordsRangeCheck::endpoint(), MonitoredService::PwnedPasswords]],
            ),
            Resolve::get($c, Logger::class),
        );
    }

    public function boot(Application $application): void
    {
    }
}
