<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Operations\Switches\OrderLevel;
use PaxofiCloud\Application\Operations\Switches\OrderLevels;
use PaxofiCloud\Application\Operations\Switches\OrderScope;

/** "New domain orders" settings for tests (OS-14): On unless a scope is named. */
final class FixedOrderLevels implements OrderLevels
{
    /** @param array<string, OrderLevel> $levels scope => setting */
    public function __construct(public array $levels = [])
    {
    }

    public function level(string $registrar, string $tld): OrderLevel
    {
        return $this->levels[OrderScope::of($registrar, $tld)] ?? OrderLevel::On;
    }
}
