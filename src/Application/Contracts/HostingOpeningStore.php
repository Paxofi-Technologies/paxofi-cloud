<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\HostingOpening;

/** Requests to open cPanel and their short-lived sealed answers (THREAT-MODEL-HOSTING.md HO-16). */
interface HostingOpeningStore
{
    public function add(HostingOpening $opening): void;

    /** @return list<HostingOpening> not answered and asked for after `$since`, oldest first */
    public function due(\DateTimeImmutable $since, int $limit): array;

    /** Only the first answer is kept. */
    public function answer(string $id, string $code, ?string $sealedLink, \DateTimeImmutable $at): void;

    /** Only for the member who asked. */
    public function find(string $identityId, string $accountId, string $id): ?HostingOpening;

    /** True for the one caller who deleted it, so a link is given out once. */
    public function delete(string $id): bool;

    public function purge(\DateTimeImmutable $before): void;
}
