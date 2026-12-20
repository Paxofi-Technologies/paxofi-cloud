<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

/**
 * Whether a switch is on (OS-3, OS-5, OS-9). Implementations fail closed: a
 * switch that cannot be read is off. `$scope` is the registrar for a
 * per-registrar switch and '' for a global one.
 */
interface SwitchReader
{
    public function isOn(OperatingSwitch $switch, string $scope = ''): bool;
}
