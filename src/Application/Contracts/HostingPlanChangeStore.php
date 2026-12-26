<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\HostingPlanChange;
use PaxofiCloud\Application\Hosting\HostingTerm;
use PaxofiCloud\Application\Hosting\PaidHostingLine;

/** Changes of plan (THREAT-MODEL-HOSTING.md HO-40 to HO-43). Customer reads filter by account. */
interface HostingPlanChangeStore
{
    /** An activated service of the account that is not over. */
    public function term(string $accountId, string $serviceId): ?HostingTerm;

    /** For the worker, which serves every account. */
    public function termOf(string $serviceId): ?HostingTerm;

    /** The service's newest change; one whose order ended unpaid or undelivered reads as cancelled. */
    public function latest(string $serviceId): ?HostingPlanChange;

    /**
     * Records a request. An unconfirmed one, or one whose order ended, makes
     * room for it. False when another change is under way.
     */
    public function ask(HostingPlanChange $change): bool;

    /** From checking to fits (null) or refused, once. */
    public function answer(string $changeId, ?string $refusal, \DateTimeImmutable $at): bool;

    /** From fits to ordered, once. */
    public function ordered(string $changeId, string $orderId, int $lineNo, int $termPriceMinor): bool;

    /**
     * From fits to applying, once, with what it will give back.
     *
     * @param array<string, int> $credits invoice ID => amount with VAT
     */
    public function applying(string $changeId, int $termPriceMinor, array $credits, \DateTimeImmutable $at): bool;

    /** The change a paid order line is for. */
    public function forLine(string $orderId, int $lineNo): ?HostingPlanChange;

    /** The next one the worker has to check, apply or credit; checks first. */
    public function due(\DateTimeImmutable $now, bool $simulated): ?HostingPlanChange;

    public function later(string $changeId, string $code, \DateTimeImmutable $nextAt): void;

    /** The server has the new package: the service and the change are updated together. False when it was not under way. */
    public function applied(string $changeId, \DateTimeImmutable $at): bool;

    public function failed(string $changeId, string $code, \DateTimeImmutable $at): void;

    /** @return array<string, int> credits not booked yet: invoice ID => amount with VAT */
    public function credits(string $changeId): array;

    /** Null: the credit could not be made, so staff have to look. */
    public function credited(string $changeId, string $invoiceId, ?string $refundId): void;

    /** From crediting to done. */
    public function finished(string $changeId, \DateTimeImmutable $at): void;

    /** @return array{amount: int, waiting: bool}|null what the change gives back; waiting until staff approve all of it */
    public function creditOf(string $changeId): ?array;

    /** @return list<PaidHostingLine> the paid lines behind the current plan, newest first */
    public function paidLines(string $serviceId): array;
}
