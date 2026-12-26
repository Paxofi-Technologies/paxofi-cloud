<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** One paid invoice line behind a service's current plan, and what it can still give back (THREAT-MODEL-HOSTING.md HO-42). */
final readonly class PaidHostingLine
{
    public function __construct(public string $invoiceId, public int $priceMinor, public int $taxMinor, public int $leftMinor)
    {
    }

    /**
     * Splits an amount without VAT over the lines, newest first, adding each
     * line's own VAT.
     *
     * @param list<self> $lines newest first
     * @return array<string, int>|null invoice ID => amount with VAT, or null when the lines cannot carry it
     */
    public static function share(int $netMinor, array $lines): ?array
    {
        $credits = [];
        foreach ($lines as $line) {
            if ($netMinor <= 0) {
                break;
            }
            $total = $line->priceMinor + $line->taxMinor;
            $net = min($netMinor, self::part(max(0, $line->leftMinor), $line->priceMinor, $total));
            $gross = min($line->leftMinor, $net + self::part($net, $line->taxMinor, $line->priceMinor));
            if ($net <= 0 || $gross <= 0) {
                continue;
            }
            $credits[$line->invoiceId] = ($credits[$line->invoiceId] ?? 0) + $gross;
            $netMinor -= $net;
        }

        return $netMinor > 0 ? null : $credits;
    }

    private static function part(int $amount, int $numerator, int $denominator): int
    {
        return (int) bcdiv(bcmul((string) $amount, (string) $numerator, 0), (string) $denominator, 0);
    }
}
