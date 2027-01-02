<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Notifications;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\StaffNoticeStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\StaffPrincipal;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The staff side of the bell (THREAT-MODEL-NOTIFICATIONS.md NB-9): the alert
 * email is queued as before, and a notice with its subject is written for the
 * staff member it went to.
 */
final readonly class StaffNotices implements EmailOutbox
{
    /** The only staff emails that make a notice, with the console page each is about. */
    public const array PAGES = [
        EmailTemplates::ORDER_NEEDS_STAFF => 'orders',
        EmailTemplates::ORDER_JOBS_WAITING => 'orders',
        EmailTemplates::REGISTRAR_UNAVAILABLE => 'orders',
        EmailTemplates::REGISTRAR_FAILOVER => 'orders',
        EmailTemplates::DOMAIN_NOT_AT_REGISTRAR => 'orders',
        EmailTemplates::DOMAIN_EXPIRY_DIFFERS => 'orders',
        EmailTemplates::DOMAIN_RENEWED_UNPAID => 'orders',
        EmailTemplates::HOSTING_SUSPENSIONS_HELD => 'hosting-accounts',
        EmailTemplates::HOSTING_TOKEN_EXPIRES => 'providers-servers',
        EmailTemplates::BILLING_PAYMENT_REVIEW => 'audit-log',
        EmailTemplates::BILLING_TOP_UP_LIMIT => 'audit-log',
        EmailTemplates::BILLING_CREDIT_HOLD => 'customer-credit',
        EmailTemplates::BILLING_MANUAL_CREDIT => 'customer-credit',
        EmailTemplates::SUPPORT_STAFF => 'support',
        EmailTemplates::ABUSE_STAFF => 'abuse-reports',
        EmailTemplates::RECONCILIATION_SERIOUS => 'reconciliation',
        EmailTemplates::BILLING_REFUND => 'refunds',
        EmailTemplates::BILLING_EXTERNAL_REFUND => 'refunds',
        EmailTemplates::SERVICE_DOWN => 'service-status',
        EmailTemplates::SERVICE_RECOVERED => 'service-status',
        EmailTemplates::EMAIL_DELIVERY_PROBLEM => 'email-delivery',
        EmailTemplates::OPERATING_SWITCH_CHANGED => 'switches',
        EmailTemplates::PROVIDER_CREDENTIAL_CHANGED => 'providers-domains',
        EmailTemplates::CREDENTIAL_REVIEW_DUE => 'providers-domains',
        EmailTemplates::PRICE_SYNC_PROBLEM => 'providers-domains',
        EmailTemplates::STAFF_ACTIVATED => 'staff',
        EmailTemplates::STAFF_SIGN_IN_RESET_NOTICE => 'staff',
        EmailTemplates::STAFF_SECURITY_CHANGE => 'account',
    ];

    public function __construct(
        private EmailOutbox $outbox,
        private StaffNoticeStore $store,
        private EmailTemplates $templates,
        private Clock $clock,
        private Logger $logger,
    ) {
    }

    public function enqueue(EmailAddress $to, string $template, array $parameters): string
    {
        $id = $this->outbox->enqueue($to, $template, $parameters);
        if (isset(self::PAGES[$template])) {
            $title = NoticeTitle::of($this->templates, $this->logger, $to, $template, $parameters, $id);
            if ($title !== null) {
                $this->store->add($to->hash(), $template, $title, $this->clock->now());
            }
        }

        return $id;
    }

    /**
     * The kinds this member may see now: those whose alert still goes to their roles.
     *
     * @return list<string>
     */
    public static function kindsFor(StaffPrincipal $member): array
    {
        return array_values(array_filter(
            array_keys(self::PAGES),
            static function (string $kind) use ($member): bool {
                $needed = self::needs($kind);

                return $needed === [] || array_filter($needed, $member->can(...)) !== [];
            },
        ));
    }

    /** @return list<Permission> any one of them is enough; none for news about the member's own sign-in */
    private static function needs(string $kind): array
    {
        return match ($kind) {
            EmailTemplates::STAFF_SECURITY_CHANGE => [],
            EmailTemplates::ORDER_NEEDS_STAFF => [Permission::ProvisioningJobManage, Permission::RefundIssue, Permission::CatalogueManage, Permission::HostingDelete, Permission::StaffManage],
            EmailTemplates::ORDER_JOBS_WAITING, EmailTemplates::REGISTRAR_UNAVAILABLE, EmailTemplates::REGISTRAR_FAILOVER,
            EmailTemplates::DOMAIN_NOT_AT_REGISTRAR, EmailTemplates::DOMAIN_EXPIRY_DIFFERS, EmailTemplates::DOMAIN_RENEWED_UNPAID,
            EmailTemplates::SERVICE_DOWN, EmailTemplates::SERVICE_RECOVERED => [Permission::ProvisioningJobManage, Permission::StaffManage],
            EmailTemplates::SUPPORT_STAFF => [Permission::TicketReply, Permission::StaffManage],
            EmailTemplates::ABUSE_STAFF => [Permission::ServiceSuspendAbuse, Permission::StaffManage],
            EmailTemplates::RECONCILIATION_SERIOUS => [Permission::RefundIssue, Permission::ProvisioningJobManage, Permission::StaffManage],
            EmailTemplates::HOSTING_SUSPENSIONS_HELD => [Permission::ServiceSuspendBilling, Permission::StaffManage],
            EmailTemplates::HOSTING_TOKEN_EXPIRES, EmailTemplates::CREDENTIAL_REVIEW_DUE => [Permission::ProviderCredentialsManage, Permission::StaffManage],
            // These go to the Billing role, which alone (with break-glass) approves refunds, and to the staff managers.
            EmailTemplates::BILLING_PAYMENT_REVIEW, EmailTemplates::BILLING_TOP_UP_LIMIT, EmailTemplates::BILLING_CREDIT_HOLD, EmailTemplates::BILLING_MANUAL_CREDIT,
            EmailTemplates::BILLING_REFUND, EmailTemplates::BILLING_EXTERNAL_REFUND => [Permission::RefundApprove, Permission::StaffManage],
            EmailTemplates::OPERATING_SWITCH_CHANGED => [Permission::OperationsSwitchesManage],
            default => [Permission::StaffManage],
        };
    }
}
