<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Existing;

use PaxofiCloud\Application\Domains\Existing\DomainListSync;
use PaxofiCloud\Application\Domains\Existing\OwnerHint;
use PaxofiCloud\Integration\Registrar\Simulated\SimulatedDomainList;
use PaxofiCloud\Tests\Support\FixedClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Masked owner emails, when a sync is due, and the simulated list (THREAT-MODEL-EXISTING-DOMAINS.md ED-2, ED-3, ED-5; E-09). */
final class OwnerHintTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string}> */
    public static function emails(): iterable
    {
        yield 'normal' => ['Sade.Obi@Gmail.com', 's•••@g•••.com'];
        yield 'two-part ending' => ['info@shop.com.ng', 'i•••@s•••.ng'];
        yield 'one letter' => ['a@b.ng', 'a•••@b•••.ng'];
        yield 'long ending is left out' => ['a@b.photography', 'a•••@b•••'];
        yield 'none' => [null, null];
        yield 'not an email' => ['not given', null];
        yield 'too long' => [str_repeat('a', 250) . '@example.com', null];
    }

    #[DataProvider('emails')]
    public function testOnlyTheFirstLettersAndTheEndingAreKept(?string $email, ?string $hint): void
    {
        self::assertSame($hint, OwnerHint::of($email));
    }

    public function testASyncIsDueWhenAskedForNeverTriedADayOldOrAnHourAfterAFailure(): void
    {
        $now = new \DateTimeImmutable('2026-12-26T12:00:00Z');
        $due = [];
        foreach ([
            new DomainListSync('namecheap'),
            new DomainListSync('namecheap', $now, $now),
            new DomainListSync('namecheap', null, $now->modify('-23 hours')),
            new DomainListSync('namecheap', null, $now->modify('-24 hours')),
            new DomainListSync('namecheap', null, $now->modify('-59 minutes'), null, 'registrar_error'),
            new DomainListSync('namecheap', null, $now->modify('-1 hour'), null, 'registrar_error'),
        ] as $sync) {
            $due[] = $sync->isDue($now);
        }
        self::assertSame([true, true, false, true, false, true], $due);
    }

    public function testTheSimulatedListIsRefusedInProduction(): void
    {
        $this->expectException(\LogicException::class);
        new SimulatedDomainList('namecheap', new FixedClock(new \DateTimeImmutable('2026-12-26T12:00:00Z')), 'production');
    }
}
