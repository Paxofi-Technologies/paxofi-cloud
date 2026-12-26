<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/**
 * What a hosting server said about itself. Its answers are untrusted input
 * (THREAT-MODEL-HOSTING.md §3), so nothing outside these bounds is accepted.
 */
final readonly class ServerReading
{
    public const int MAX_PACKAGES = 200;
    public const string PACKAGE_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9 ._-]{0,62}[A-Za-z0-9])?$/D';

    /** @param list<string> $packages WHM package names */
    public function __construct(public int $accounts, public int $diskPercent, public array $packages)
    {
        if ($accounts < 0 || $accounts > 100_000 || $diskPercent < 0 || $diskPercent > 100 || count($packages) > self::MAX_PACKAGES) {
            throw new \InvalidArgumentException('The server reading is out of range.');
        }
        foreach ($packages as $package) {
            if (!self::isPackage($package)) {
                throw new \InvalidArgumentException('The server named a package we do not accept.');
            }
        }
    }

    public static function isPackage(string $name): bool
    {
        return preg_match(self::PACKAGE_PATTERN, $name) === 1;
    }
}
