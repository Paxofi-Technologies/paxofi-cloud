<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Operations\Switches;

/**
 * The "New domain orders" setting of a registrar for an extension (OS-14,
 * OS-15). Implementations fail closed: settings that cannot be read are
 * Paused (OS-18).
 */
interface OrderLevels
{
    public function level(string $registrar, string $tld): OrderLevel;
}
