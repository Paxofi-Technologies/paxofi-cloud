<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

use PaxofiCloud\Application\Documents\PdfWriter;

/**
 * The invoice and credit note layouts (payments threat model PD-3, PD-5,
 * PD-6): A4 in the brand navy with an orange accent, the PaxofiCloud logo
 * and the seller block top left, the document title and numbers top right, the status in large type on
 * its own colour, the bill-to snapshot, the lines, the tax breakdown and the
 * total. Every customer-supplied field is cut to its column width.
 */
final class DocumentLayout
{
    private const float LEFT = 48.0;
    private const float RIGHT = 547.0;
    private const float BOTTOM = 770.0;
    // Money columns 95 points apart: room for NGN 1,000,000,000.00 at 8.5 points.
    private const float TAX_RIGHT = 442.0;
    private const float AMOUNT_RIGHT = 347.0;
    private const float TOTALS_LEFT = 292.0;
    private const string NAVY = '#0B1F3A';
    private const string BLUE = '#1F56E0';
    private const string ORANGE = '#FF6A13';
    private const string WHITE = '#FFFFFF';
    private const string MUTED = '#5B6678';
    private const string LINE = '#DDE3EC';
    /** The background and text colour of each kind of status: settled, waiting for money, closed. */
    private const array SETTLED = ['#E8F7EE', '#1A6E3C'];
    private const array WAITING = ['#FFF6E0', '#8A5300'];
    private const array CLOSED = ['#EBEFF5', '#2E3747'];
    private const string ZONE = 'Africa/Lagos';
    private const array GATEWAYS = ['paystack' => 'Paystack', 'flutterwave' => 'Flutterwave'];

    public static function invoice(InvoiceDocument $invoice, SellerDetails $seller): string
    {
        $pdf = new PdfWriter();
        self::page($pdf);
        $y = self::header($pdf, $seller, 'INVOICE', [
            ['Invoice number', $invoice->number],
            ['Order number', $invoice->orderNumber],
            ['Issued', self::date($invoice->issuedAt)],
            ['Due', self::date($invoice->dueAt)],
        ]);

        [$status, $detail] = self::invoiceStatus($invoice);
        $colors = match ($invoice->status) {
            'paid' => self::SETTLED,
            'unpaid', 'partially_paid' => self::WAITING,
            default => self::CLOSED,
        };
        $y = self::statusBanner($pdf, $y, $status, $detail, $colors);
        $y = self::billTo($pdf, $y, $invoice->billTo);

        // Lines.
        $columns = static function (PdfWriter $pdf, float $y): float {
            $pdf->box(self::LEFT, $y, self::RIGHT - self::LEFT, 22, color: self::NAVY);
            $pdf->text(self::LEFT + 10, $y + 14.5, 'Description', 8.5, true, color: self::WHITE);
            $pdf->text(self::AMOUNT_RIGHT, $y + 14.5, 'Amount', 8.5, true, 'right', color: self::WHITE);
            $pdf->text(self::TAX_RIGHT, $y + 14.5, 'Tax', 8.5, true, 'right', color: self::WHITE);
            $pdf->text(self::RIGHT - 10, $y + 14.5, 'Total', 8.5, true, 'right', color: self::WHITE);

            return $y + 22;
        };
        $y = $columns($pdf, $y);
        foreach ($invoice->lines as $line) {
            // The whole description, on as many lines as it needs: the buyer must be able to read what the document is for.
            $description = PdfWriter::wrap($line->description, self::AMOUNT_RIGHT - 104 - self::LEFT);
            $height = 23 + (count($description) - 1) * 11;
            if ($y + $height + 1 > self::BOTTOM) {
                self::footer($pdf, $seller, $invoice->number);
                self::page($pdf);
                $pdf->text(self::LEFT, 60, $invoice->number . ' (continued)', 10, true, color: self::NAVY);
                $y = $columns($pdf, 76);
            }
            foreach ($description as $i => $part) {
                $pdf->text(self::LEFT + 10, $y + 15 + $i * 11, $part);
            }
            $pdf->text(self::AMOUNT_RIGHT, $y + 15, self::money($line->amountMinor, $invoice->currency), 8.5, false, 'right');
            $pdf->text(self::TAX_RIGHT, $y + 15, self::money($line->taxMinor, $invoice->currency), 8.5, false, 'right');
            $pdf->text(self::RIGHT - 10, $y + 15, self::money($line->totalMinor, $invoice->currency), 8.5, true, 'right');
            $pdf->rule(self::LEFT, self::RIGHT, $y + $height, color: self::LINE);
            $y += $height;
        }

        if ($y + 100 > self::BOTTOM) {
            self::footer($pdf, $seller, $invoice->number);
            self::page($pdf);
            $y = 60;
        }
        $y = self::totals($pdf, $y + 10, $invoice->currency, [
            ['Subtotal', $invoice->subtotalMinor, false],
            [sprintf('%s %s (%s)', $invoice->taxName, self::rate($invoice->taxRateBp), $invoice->taxCountry), $invoice->taxMinor, false],
            ['Total', $invoice->totalMinor, true],
        ]);

        if ($invoice->creditNoteNumbers !== []) {
            $y += 16;
            $pdf->text(self::LEFT, $y, 'Credit notes issued against this invoice: ' . implode(', ', $invoice->creditNoteNumbers), 8.5, false, 'left', self::RIGHT - self::LEFT);
        }

        self::footer($pdf, $seller, $invoice->number);

        return $pdf->render();
    }

    public static function creditNote(CreditNoteDocument $note, SellerDetails $seller): string
    {
        $pdf = new PdfWriter();
        self::page($pdf);
        $y = self::header($pdf, $seller, 'CREDIT NOTE', [
            ['Credit note number', $note->number],
            ['Issued', self::date($note->issuedAt)],
            ['Against invoice', $note->invoiceNumber],
            ['Invoice date', self::date($note->invoiceIssuedAt)],
        ]);
        $y = self::statusBanner($pdf, $y, 'CREDITED', 'This credit note reduces the amount of invoice ' . $note->invoiceNumber . '.', self::SETTLED);
        $y = self::billTo($pdf, $y, $note->billTo);

        $rows = [
            ['Amount credited before tax', $note->netMinor, false],
            [sprintf('%s %s (%s)', $note->taxName, self::rate($note->taxRateBp), $note->taxCountry), $note->taxMinor, false],
        ];
        if ($note->surchargeMinor > 0) {
            $rows[] = ['Processing fee refunded', $note->surchargeMinor, false];
        }
        $rows[] = ['Total credited', $note->totalMinor, true];
        $y = self::totals($pdf, $y, $note->currency, $rows);

        $y += 22;
        $pdf->text(self::LEFT, $y, 'Reason: ' . $note->reasonLabel, 9, false, 'left', self::RIGHT - self::LEFT);
        $pdf->text(self::LEFT, $y + 14, $note->destination === 'credit'
            ? 'Refunded to: account credit with PaxofiCloud.'
            : 'Refunded to: the card or bank account used for the payment.', 9, false, 'left', self::RIGHT - self::LEFT);

        self::footer($pdf, $seller, $note->number);

        return $pdf->render();
    }

    /** @return array{string, string} the status in large type and the line under it */
    private static function invoiceStatus(InvoiceDocument $invoice): array
    {
        $paid = match (true) {
            $invoice->payment === null => '',
            $invoice->payment->gateway === InvoicePayment::ACCOUNT_CREDIT => sprintf('Paid on %s from account credit.', self::date($invoice->payment->paidAt)),
            default => sprintf(
                'Paid on %s via %s, payment reference %s.',
                self::date($invoice->payment->paidAt),
                self::GATEWAYS[$invoice->payment->gateway] ?? $invoice->payment->gateway,
                $invoice->payment->reference,
            ),
        };

        return match ($invoice->status) {
            'paid' => [$invoice->creditNoteNumbers === [] ? 'PAID' : 'PAID, PART CREDITED', $paid],
            'refunded' => ['REFUNDED', trim($paid . ' Credited in full; see the credit notes below.')],
            'partially_paid' => ['PART PAID', 'Amount still due by ' . self::date($invoice->dueAt) . '.'],
            'cancelled' => ['CANCELLED', 'This invoice was cancelled and is not payable. It is not a receipt.'],
            'unpaid' => ['UNPAID', 'Payment due by ' . self::date($invoice->dueAt) . '. This invoice is not a receipt.'],
            default => [strtoupper(str_replace('_', ' ', $invoice->status)), ''],
        };
    }

    /** Starts a page with the brand band across the top edge. */
    private static function page(PdfWriter $pdf): void
    {
        $pdf->newPage();
        $pdf->box(0, 0, PdfWriter::WIDTH, 10, color: self::NAVY);
        $pdf->box(self::LEFT, 0, 72, 10, color: self::ORANGE);
    }

    /** @param list<array{string, string}> $facts */
    private static function header(PdfWriter $pdf, SellerDetails $seller, string $title, array $facts): float
    {
        $pdf->logoMark(self::LEFT, 40, 32);
        $pdf->text(self::LEFT + 41, 63, 'Paxofi', 19, true, color: self::NAVY);
        $pdf->text(self::LEFT + 43 + PdfWriter::width('Paxofi', 19, true), 63, 'Cloud', 19, color: self::BLUE);
        $pdf->text(self::LEFT, 94, $seller->name, 11, true, 'left', 270, self::NAVY);
        $y = 108.0;
        $sellerLines = $seller->address;
        foreach ([['RC', $seller->rcNumber], ['TIN', $seller->tin], ['VAT', $seller->vatNumber], ['', $seller->email]] as [$label, $value]) {
            if ($value !== null) {
                $sellerLines[] = $label === '' ? $value : $label . ' ' . $value;
            }
        }
        foreach ($sellerLines as $line) {
            $pdf->text(self::LEFT, $y, $line, 8.5, false, 'left', 270, self::MUTED);
            $y += 11.5;
        }

        $pdf->text(self::RIGHT, 64, $title, 24, true, 'right', color: self::NAVY);
        $right = 86.0;
        foreach ($facts as [$label, $value]) {
            $pdf->text(440, $right, $label, 8.5, false, 'right', color: self::MUTED);
            $pdf->text(self::RIGHT, $right, $value, 8.5, true, 'right', 100);
            $right += 13;
        }

        return max($y, $right) + 14;
    }

    /** @param array{string, string} $colors background and text */
    private static function statusBanner(PdfWriter $pdf, float $y, string $status, string $detail, array $colors): float
    {
        // The line under the status wraps (at most three lines) instead of being cut short.
        $lines = $detail === '' ? [] : self::wrap($detail, 8.5, self::RIGHT - self::LEFT - 28, 3);
        $height = $lines === [] ? 30.0 : 32.0 + 12.0 * count($lines);
        [$background, $ink] = $colors;
        $pdf->box(self::LEFT, $y, self::RIGHT - self::LEFT, $height, color: $background);
        $pdf->box(self::LEFT, $y, 4, $height, color: $ink);
        $pdf->text(self::LEFT + 16, $y + 21, $status, 15, true, color: $ink);
        foreach ($lines as $i => $line) {
            $pdf->text(self::LEFT + 16, $y + 36 + 12 * $i, $line, 8.5, false, 'left', self::RIGHT - self::LEFT - 28);
        }

        return $y + $height + 18;
    }

    /**
     * Splits text at spaces into lines no wider than $width. Past $maxLines the last line is cut by
     * PdfWriter::text, so a document never runs into the next block.
     *
     * @return list<string>
     */
    private static function wrap(string $text, float $size, float $width, int $maxLines): array
    {
        $lines = [];
        $current = '';
        foreach (preg_split('/\s+/', trim($text)) ?: [] as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($current !== '' && PdfWriter::width($candidate, $size) > $width) {
                $lines[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }
        if (count($lines) > $maxLines) {
            $lines = [...array_slice($lines, 0, $maxLines - 1), implode(' ', array_slice($lines, $maxLines - 1))];
        }

        return $lines;
    }

    private static function billTo(PdfWriter $pdf, float $y, BillTo $billTo): float
    {
        $pdf->text(self::LEFT, $y, 'Bill to', 8.5, false, color: self::MUTED);
        $y += 14;
        foreach ($billTo->lines() as $i => $line) {
            $pdf->text(self::LEFT, $y, $line, 9, $i === 0, 'left', 320);
            $y += 12;
        }
        if ($billTo->tin !== null) {
            $pdf->text(self::LEFT, $y, 'TIN ' . $billTo->tin, 9, false, 'left', 320);
            $y += 12;
        }

        return $y + 14;
    }

    /** @param list<array{string, int, bool}> $rows label, amount, emphasised */
    private static function totals(PdfWriter $pdf, float $y, string $currency, array $rows): float
    {
        foreach ($rows as [$label, $amount, $strong]) {
            if ($strong) {
                $pdf->box(self::TOTALS_LEFT, $y + 4, self::RIGHT - self::TOTALS_LEFT, 28, color: self::NAVY);
                $pdf->text(self::TOTALS_LEFT + 12, $y + 22, $label, 11, true, 'left', 100, self::WHITE);
                $pdf->text(self::RIGHT - 10, $y + 22, self::money($amount, $currency), 11, true, 'right', color: self::WHITE);
                $y += 32;
                continue;
            }
            $pdf->text(self::TOTALS_LEFT + 12, $y + 10, $label, 9, false, 'left', 135, self::MUTED);
            $pdf->text(self::RIGHT - 10, $y + 10, self::money($amount, $currency), 9, false, 'right');
            $y += 16;
        }

        return $y;
    }

    private static function footer(PdfWriter $pdf, SellerDetails $seller, string $number): void
    {
        $pdf->rule(self::LEFT, self::RIGHT, 795, color: self::LINE);
        $text = $seller->name . ' - ' . $number . ' - page ' . $pdf->pageCount();
        if ($seller->email !== null) {
            $text .= ' - Questions: ' . $seller->email;
        }
        $pdf->text(self::LEFT, 808, $text, 7.5, false, 'left', self::RIGHT - self::LEFT, self::MUTED);
    }

    /** "NGN 1,075,000.00": the built-in fonts have no naira sign (PD-3). */
    public static function money(int $minor, string $currency): string
    {
        $sign = $minor < 0 ? '-' : '';
        $minor = abs($minor);

        return sprintf('%s%s %s.%02d', $sign, $currency, number_format(intdiv($minor, 100)), $minor % 100);
    }

    public static function rate(int $basisPoints): string
    {
        $whole = intdiv($basisPoints, 100);
        $fraction = rtrim(sprintf('%02d', $basisPoints % 100), '0');

        return $whole . ($fraction === '' ? '' : '.' . $fraction) . '%';
    }

    private static function date(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y');
    }
}
