<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use PaxofiCloud\Http\CustomerRoutes;
use PaxofiCloud\Tests\Support\TenantIsolationCases;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-IDENTITY T-36: a new customer route needs an isolation test, or a written reason why it has none. */
final class TenantIsolationCoverageTest extends TestCase
{
    public function testEverySignedInRouteIsPlacedOnce(): void
    {
        $signedIn = array_keys(array_filter(CustomerRoutes::RULES, static fn (string $rule): bool => $rule !== CustomerRoutes::PUBLIC));
        $placed = [...array_keys(TenantIsolationCases::NAMES_AN_OBJECT), ...array_keys(TenantIsolationCases::NAMES_NO_OBJECT)];
        sort($signedIn);
        sort($placed);
        self::assertSame($signedIn, $placed);
    }

    public function testEveryCaseNamesAnObject(): void
    {
        $empty = array_filter(
            TenantIsolationCases::NAMES_AN_OBJECT,
            static fn (array $input): bool => preg_grep('/^\{[a-z_]+\}$/D', array_filter($input, is_string(...))) === [],
        );
        self::assertSame([], array_keys($empty));
    }
}
