<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;

/** Global switches that a test turns on and off; every other switch is off. */
final class FixedSwitchReader implements SwitchReader
{
    /** @var list<OperatingSwitch> */
    public array $on;

    public function __construct(OperatingSwitch ...$on)
    {
        $this->on = array_values($on);
    }

    public function isOn(OperatingSwitch $switch, string $scope = ''): bool
    {
        return $scope === '' && in_array($switch, $this->on, true);
    }
}
