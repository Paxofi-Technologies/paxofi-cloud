<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

use PaxofiCloud\Domain\Reconciliation\Difference;

/** What the daily reads know about our domains and the registrars' lists (THREAT-MODEL-RECONCILIATION.md RC-5, RC-6). */
interface OurDomains
{
    /**
     * Every registrar that holds a domain of ours or has a list.
     *
     * @return list<array{registrar: string, has_list: bool, list_completed_at: ?\DateTimeImmutable}>
     */
    public function registrars(): array;

    /** @return array{all: int, unread: int} domains of ours there; unread: without an answer of the registrar since $readSince */
    public function read(string $registrar, \DateTimeImmutable $readSince, \DateTimeImmutable $now): array;

    /** @return list<Difference> */
    public function differences(string $registrar, \DateTimeImmutable $now): array;
}
