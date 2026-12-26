<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** The cPanel user name we choose (THREAT-MODEL-HOSTING.md HO-12): random, so it says nothing about the customer. */
final readonly class HostingUserName
{
    private const string LETTERS = 'abcdefghijklmnopqrstuvwxyz';

    public static function random(): string
    {
        do {
            $name = self::LETTERS[random_int(0, 25)];
            for ($i = 0; $i < 7; $i++) {
                $name .= (self::LETTERS . '0123456789')[random_int(0, 35)];
            }
        } while (!self::isValid($name));

        return $name;
    }

    public static function isValid(string $name): bool
    {
        return preg_match('/^(?!test)[a-z][a-z0-9]{7}$/D', $name) === 1;
    }
}
