<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Identity;

use PaxofiCloud\Domain\Identity\CustomerPermission as P;
use PaxofiCloud\Domain\Identity\CustomerRole;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-IDENTITY §6.33, T-69: the fixed, deny-by-default matrix. */
final class CustomerRoleTest extends TestCase
{
    public function testTheMatrixIsExactlyTheThreatModelTable(): void
    {
        $expected = [
            'owner' => ['orders.view', 'domains.view', 'billing.view', 'payments.make', 'orders.place', 'orders.cancel', 'domains.manage', 'account.billing_details', 'hosting.view', 'hosting.manage', 'support.view', 'support.manage'],
            'admin' => ['orders.view', 'domains.view', 'billing.view', 'payments.make', 'orders.place', 'orders.cancel', 'domains.manage', 'hosting.view', 'hosting.manage', 'support.view', 'support.manage'],
            'billing' => ['orders.view', 'domains.view', 'billing.view', 'payments.make', 'hosting.view', 'support.view', 'support.manage'],
            'technical' => ['orders.view', 'domains.view', 'domains.manage', 'hosting.view', 'hosting.manage', 'support.view', 'support.manage'],
            'read_only' => ['orders.view', 'domains.view', 'billing.view', 'hosting.view', 'support.view'],
        ];
        $actual = [];
        foreach (CustomerRole::cases() as $role) {
            $values = array_map(static fn (P $p): string => $p->value, $role->permissions());
            sort($values);
            $actual[$role->value] = $values;
        }
        foreach ($expected as &$values) {
            sort($values);
        }
        self::assertSame($expected, $actual);
    }

    public function testOnlyTheOwnerSavesBillingDetails(): void
    {
        foreach (CustomerRole::cases() as $role) {
            self::assertSame($role === CustomerRole::Owner, $role->can(P::BillingDetails), $role->value);
        }
    }

    public function testReadOnlyChangesNothing(): void
    {
        foreach ([P::PaymentsMake, P::OrdersPlace, P::OrdersCancel, P::DomainsManage, P::BillingDetails, P::SupportManage] as $write) {
            self::assertFalse(CustomerRole::ReadOnly->can($write), $write->value);
        }
    }

    public function testAnUnknownStoredRoleGrantsNothing(): void
    {
        self::assertNull(CustomerRole::fromStored('superuser'));
        self::assertNull(CustomerRole::fromStored(''));
        self::assertNull(CustomerRole::fromStored(null));
        self::assertSame(CustomerRole::ReadOnly, CustomerRole::fromStored('read_only'));
    }
}
