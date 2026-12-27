<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\HostingService;
use PaxofiCloud\Application\Hosting\HostingServiceLine;

/** Hosting services (THREAT-MODEL-HOSTING.md HO-9, HO-31). Customer reads filter by account. */
interface HostingServiceStore
{
    public const string RESERVED = 'reserved';
    public const string DOMAIN_TAKEN = 'domain_taken';
    public const string USER_TAKEN = 'user_taken';

    public function line(string $orderId, int $lineNo): ?HostingServiceLine;

    /** The line's service, unless it was abandoned. */
    public function forLine(string $orderId, int $lineNo): ?HostingService;

    /**
     * Writes the service before any call that creates something (HO-3). A
     * service left behind by a failed job gives the domain back first.
     *
     * @return self::RESERVED|self::DOMAIN_TAKEN|self::USER_TAKEN
     */
    public function reserve(HostingService $service, \DateTimeImmutable $at): string;

    /** Creating to active, once. False when it was not creating. */
    public function activate(string $id, \DateTimeImmutable $paidUntil, \DateTimeImmutable $at): bool;

    /** @return array<string, int> server ID => services with an account on it, ended ones included (HO-55) */
    public function liveCounts(): array;

    /** @phpstan-impure */
    public function find(string $accountId, string $id): ?HostingService;

    /**
     * The account's paid hosting, newest first; one being set up has no ID or a creating state.
     *
     * @return list<array{id: ?string, domain: string, plan: string, cycle: string, state: string, paid_until: ?\DateTimeImmutable, simulated: bool, change: array{plan: string, state: string}|null, renews: bool, stopped_for: 'unpaid'|'other'|null, stop_cause: ?string, extra_days: int, removed_at: ?\DateTimeImmutable, renewal: array{invoice_number: string, total: int, price: int, last_price: int, currency: string, paying: bool}|null, closure: array{kept_until: \DateTimeImmutable, held: bool, comeback: ?string, pay_until: ?\DateTimeImmutable}|null}>
     */
    public function listFor(string $accountId): array;

    /**
     * For staff, newest first; `$domain` narrows to names that start with it.
     *
     * @return list<array{id: string, account_id: string, order_id: string, order_number: string, domain: string, plan: string, package: string, cycle: string, state: string, server: string, user_name: string, simulated: bool, created_at: \DateTimeImmutable, paid_until: ?\DateTimeImmutable, change: array{plan: string, state: string, code: ?string}|null, credit_stuck: bool, renewal_invoice: ?string, renewal_refunded: 'before_start'|'after_start'|null, renews: bool, extra_days: int, removed_at: ?\DateTimeImmutable, stop: array{cause: string, note: string, by: ?string, at: \DateTimeImmutable}|null, closure: array{kept_until: \DateTimeImmutable, noticed_at: ?\DateTimeImmutable, hold: array{at: \DateTimeImmutable, note: string, by: ?string}|null, comeback: ?string}|null, stop_reasons: list<string>, server_waits: bool, server_code: ?string}>
     */
    public function search(string $domain, int $limit): array;
}
