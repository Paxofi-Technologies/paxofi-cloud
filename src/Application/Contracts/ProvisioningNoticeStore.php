<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/**
 * What the customer's "it is ready" emails say (THREAT-MODEL-TRANSACTIONAL-EMAIL.md
 * E-19). Null when nothing was recorded for the line; a null address when the
 * account has no active owner.
 */
interface ProvisioningNoticeStore
{
    /**
     * @return array{domain: string, until: \DateTimeImmutable, owner_email: ?string, owner_name: string}|null
     * @phpstan-impure
     */
    public function domain(string $orderId, int $lineNo): ?array;

    /**
     * @return array{domain: string, plan: string, until: \DateTimeImmutable, owner_email: ?string, owner_name: string}|null
     * @phpstan-impure
     */
    public function hosting(string $orderId, int $lineNo): ?array;
}
