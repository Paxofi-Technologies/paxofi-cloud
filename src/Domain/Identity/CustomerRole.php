<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Identity;

/**
 * A member's role in a customer account (`account_members.role`), and the
 * fixed, deny-by-default permissions each role carries (§6.33).
 */
enum CustomerRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Billing = 'billing';
    case Technical = 'technical';
    case ReadOnly = 'read_only';

    /** @return list<CustomerPermission> */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => CustomerPermission::cases(),
            self::Admin => [
                CustomerPermission::OrdersView, CustomerPermission::DomainsView, CustomerPermission::BillingView,
                CustomerPermission::PaymentsMake, CustomerPermission::OrdersPlace, CustomerPermission::OrdersCancel,
                CustomerPermission::DomainsManage, CustomerPermission::HostingView, CustomerPermission::HostingManage,
                CustomerPermission::SupportView, CustomerPermission::SupportManage,
            ],
            self::Billing => [CustomerPermission::OrdersView, CustomerPermission::DomainsView, CustomerPermission::BillingView, CustomerPermission::PaymentsMake, CustomerPermission::HostingView, CustomerPermission::SupportView, CustomerPermission::SupportManage],
            self::Technical => [CustomerPermission::OrdersView, CustomerPermission::DomainsView, CustomerPermission::DomainsManage, CustomerPermission::HostingView, CustomerPermission::HostingManage, CustomerPermission::SupportView, CustomerPermission::SupportManage],
            self::ReadOnly => [CustomerPermission::OrdersView, CustomerPermission::DomainsView, CustomerPermission::BillingView, CustomerPermission::HostingView, CustomerPermission::SupportView],
        };
    }

    public function can(CustomerPermission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /** A stored value this code does not know grants nothing. */
    public static function fromStored(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }
}
