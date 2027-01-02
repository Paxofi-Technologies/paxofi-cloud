<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Notifications;

use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Notifications\CustomerNotices;
use PaxofiCloud\Application\Notifications\StaffNotices;
use PaxofiCloud\Application\Staff\StaffPrincipal;
use PaxofiCloud\Domain\Staff\StaffRole;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-NOTIFICATIONS.md NB-9 (N-8): what each role's bell may show. */
final class StaffNoticesTest extends TestCase
{
    /** Pages a role's alerts are about, for every role; changing who sees what means changing this list, in review. */
    private const array PAGES = [
        'support' => ['account', 'support'],
        'billing' => ['account', 'audit-log', 'customer-credit', 'hosting-accounts', 'orders', 'reconciliation', 'refunds', 'support'],
        'provisioning_operator' => ['account', 'orders', 'reconciliation', 'service-status', 'support'],
        'abuse' => ['abuse-reports', 'account', 'support'],
        'catalogue' => ['account', 'orders'],
        'finance' => ['account', 'orders', 'reconciliation'],
        'security_admin' => ['abuse-reports', 'account', 'audit-log', 'customer-credit', 'email-delivery', 'hosting-accounts', 'orders', 'providers-domains', 'providers-servers', 'reconciliation', 'refunds', 'service-status', 'staff', 'support', 'switches'],
        'super_admin' => ['abuse-reports', 'account', 'audit-log', 'customer-credit', 'email-delivery', 'hosting-accounts', 'orders', 'providers-domains', 'providers-servers', 'reconciliation', 'refunds', 'service-status', 'staff', 'support', 'switches'],
    ];

    public function testEachRoleSeesOnlyTheAlertsThatGoToIt(): void
    {
        $seen = [];
        foreach (StaffRole::cases() as $role) {
            $pages = array_values(array_unique(array_map(
                static fn (string $kind): string => StaffNotices::PAGES[$kind] ?? '',
                StaffNotices::kindsFor(new StaffPrincipal('a', [$role])),
            )));
            sort($pages);
            $seen[$role->value] = $pages;
        }
        self::assertSame(self::PAGES, $seen);
        self::assertSame([EmailTemplates::STAFF_SECURITY_CHANGE], StaffNotices::kindsFor(new StaffPrincipal('a', [])));
    }

    /** N-2: no way in, and never both a customer's and a staff member's. */
    public function testSignInCodesInvitationsAndCustomerEmailsAreNotListed(): void
    {
        $kinds = array_keys(StaffNotices::PAGES);
        self::assertSame([], array_diff($kinds, EmailTemplates::names()));
        self::assertSame([], array_intersect($kinds, array_keys(CustomerNotices::AREAS)));
        self::assertSame([], array_intersect($kinds, [EmailTemplates::STAFF_INVITATION, EmailTemplates::STAFF_SIGN_IN_RESET, EmailTemplates::STAFF_SIGN_IN_CODE]));
        // FIND_IN_SET splits on commas.
        self::assertSame([], array_filter($kinds, static fn (string $kind): bool => preg_match('/^[a-z-]{1,64}$/D', $kind) !== 1));
    }
}
