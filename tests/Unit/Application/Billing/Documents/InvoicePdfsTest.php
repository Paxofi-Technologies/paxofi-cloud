<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Billing\Documents;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Billing\Documents\BillTo;
use PaxofiCloud\Application\Billing\Documents\CreditNoteDocument;
use PaxofiCloud\Application\Billing\Documents\InvoiceDocument;
use PaxofiCloud\Application\Billing\Documents\InvoiceLine;
use PaxofiCloud\Application\Billing\Documents\InvoicePayment;
use PaxofiCloud\Application\Billing\Documents\InvoicePdfRefused;
use PaxofiCloud\Application\Billing\Documents\InvoicePdfs;
use PaxofiCloud\Application\Billing\Documents\SellerDetails;
use PaxofiCloud\Application\Contracts\InvoiceDocumentStore;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemorySellerDetailsStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\PdfInspector;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Invoice and credit note PDFs (payments threat model PD-1 to PD-9, PT-55 to PT-61). */
final class InvoicePdfsTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string ORDER = 'd3000000000000000000000000000001';
    private const string NOTE = 'c4000000000000000000000000000001';
    private const string SUPPORT = 'e0000000000000000000000000000000';
    private const string CATALOGUE = 'c0000000000000000000000000000000';

    private InMemoryAuditLog $log;
    private ScriptedRateLimiter $limiter;
    private FakeDocumentStore $store;
    private InMemorySellerDetailsStore $sellerStore;

    protected function setUp(): void
    {
        $this->log = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
        $this->store = new FakeDocumentStore();
        $this->store->invoice = self::invoice();
        $this->store->note = self::creditNote();
    }

    public function testTheCustomersInvoiceShowsTheSellerBuyerLinesAndTotals(): void
    {
        $file = $this->pdfs()->customerInvoice(self::ACCOUNT, self::ORDER);
        $text = PdfInspector::text($file->bytes);

        self::assertSame('PXC-2026-000042.pdf', $file->filename);
        self::assertSame([self::ORDER, self::ACCOUNT], $this->store->asked);
        self::assertTrue(PdfInspector::xrefIsValid($file->bytes));
        foreach ([
            'Paxofi Technologies Ltd', '12 Example Street', 'TIN 12345678-0001', 'RC 1234567',
            'PXC-2026-000042', 'ORD-2026-000042', 'Ada Obi', 'Obi Ventures',
            'Domain registration: example.ng (1 year)',
            'NGN 1,000,000.00', 'NGN 75,000.00', 'NGN 1,075,000.00', '7.5%',
            'PAID', 'via Paystack', 'PXC-0123456789ABCDEFGHJKMNPQRS', 'CN-2026-000003',
        ] as $expected) {
            self::assertStringContainsString($expected, $text);
        }
        self::assertStringNotContainsString('+2348000000000', $text, 'the phone number is never printed (PD-5)');
    }

    public function testAnUnpaidInvoiceSaysSo(): void
    {
        $this->store->invoice = self::invoice(status: 'unpaid', payment: null, creditNotes: []);

        $text = PdfInspector::text($this->pdfs()->customerInvoice(self::ACCOUNT, self::ORDER)->bytes);

        self::assertStringContainsString('UNPAID', $text);
        self::assertStringNotContainsString('Paid on', $text);
    }

    public function testAnInvoicePaidFromAccountCreditSaysSoWithNoGatewayOrReference(): void
    {
        $this->store->invoice = self::invoice(payment: new InvoicePayment(new \DateTimeImmutable('2026-03-02 10:00:00 UTC'), InvoicePayment::ACCOUNT_CREDIT, ''), creditNotes: []);

        $text = (string) preg_replace('/\s+/', ' ', PdfInspector::text($this->pdfs()->customerInvoice(self::ACCOUNT, self::ORDER)->bytes));

        self::assertStringContainsString('PAID', $text);
        self::assertStringContainsString('from account credit.', $text);
        self::assertStringNotContainsString('via', $text);
        self::assertStringNotContainsString('payment reference', $text);
    }

    public function testARefundedInvoiceSaysSoInFullWithoutCuttingTheLineShort(): void
    {
        $this->store->invoice = self::invoice(status: 'refunded');

        $text = PdfInspector::text($this->pdfs()->customerInvoice(self::ACCOUNT, self::ORDER)->bytes);

        self::assertStringContainsString('REFUNDED', $text);
        self::assertStringContainsString('PXC-0123456789ABCDEFGHJKMNPQRS', $text);
        self::assertStringContainsString('credit notes below.', (string) preg_replace('/\s+/', ' ', $text));
        self::assertStringNotContainsString('...', $text, 'the status line wraps instead of being cut');
    }

    public function testALongDescriptionIsPrintedInFull(): void
    {
        $longest = str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.com.ng';
        $this->store->invoice = self::invoice(lines: [
            new InvoiceLine('Domain registration: rehearsal-shop.com (1 year)', 100_000_000, 7_500_000, 107_500_000),
            new InvoiceLine('Web hosting: Starter for ' . $longest . ' (1 year)', 1_000, 75, 1_075),
        ]);

        $text = PdfInspector::text($this->pdfs()->customerInvoice(self::ACCOUNT, self::ORDER)->bytes);

        self::assertStringContainsString('Domain registration: rehearsal-shop.com (1 year)', (string) preg_replace('/\s+/', ' ', $text));
        self::assertStringContainsString('Webhosting:Starterfor' . $longest . '(1year)', (string) preg_replace('/\s+/', '', $text));
        self::assertStringNotContainsString('...', $text);
    }

    public function testManyLinesRunOntoMorePagesWithTheTotalsOnce(): void
    {
        $lines = [];
        for ($i = 1; $i <= 90; ++$i) {
            $lines[] = new InvoiceLine('Domain registration: line-' . $i . '.com (1 year)', 1_000, 75, 1_075);
        }
        $this->store->invoice = self::invoice(lines: $lines);

        $bytes = $this->pdfs()->customerInvoice(self::ACCOUNT, self::ORDER)->bytes;
        $text = PdfInspector::text($bytes);

        self::assertGreaterThan(1, count(PdfInspector::streams($bytes)));
        self::assertStringContainsString('line-1.com', $text);
        self::assertStringContainsString('line-90.com', $text);
        self::assertSame(1, substr_count($text, 'NGN 1,075,000.00'), 'one totals block');
    }

    public function testTheCreditNoteNamesItsInvoiceAndReason(): void
    {
        $file = $this->pdfs()->customerCreditNote(self::ACCOUNT, self::NOTE);
        $text = PdfInspector::text($file->bytes);

        self::assertSame('CN-2026-000003.pdf', $file->filename);
        foreach (['CREDIT NOTE', 'CN-2026-000003', 'PXC-2026-000042', 'Customer request', 'NGN 107,500.00', 'Ada Obi'] as $expected) {
            self::assertStringContainsString($expected, $text);
        }
    }

    public function testAnotherAccountsDocumentIsNotFound(): void
    {
        $this->store->invoice = null;

        $this->expectRefusal(InvoicePdfRefused::NOT_FOUND, fn () => $this->pdfs()->customerInvoice(self::ACCOUNT, self::ORDER));
    }

    public function testAMalformedIdIsNotFoundWithoutAQuery(): void
    {
        $this->expectRefusal(InvoicePdfRefused::NOT_FOUND, fn () => $this->pdfs()->customerInvoice(self::ACCOUNT, "' OR 1=1 --"));
        self::assertSame([], $this->store->asked);
    }

    public function testWithoutTheSellerDetailsNothingIsProduced(): void
    {
        $pdfs = $this->pdfs(seller: false);

        self::assertFalse($pdfs->available());
        $this->expectRefusal(InvoicePdfRefused::UNAVAILABLE, fn () => $pdfs->customerInvoice(self::ACCOUNT, self::ORDER));
        self::assertSame([], $this->store->asked);
    }

    public function testAStoredRowThatFailsValidationCountsAsMissing(): void
    {
        // PT-69: checked again on every read, not only when saved.
        $pdfs = $this->pdfs();
        $this->sellerStore->row = ['name' => "Paxofi\x07", 'address' => 'Lagos', 'rc' => '', 'tin' => '1', 'vat' => '', 'email' => '', 'updated_at' => new \DateTimeImmutable()];

        self::assertFalse($pdfs->available());
        $this->expectRefusal(InvoicePdfRefused::UNAVAILABLE, fn () => $pdfs->customerInvoice(self::ACCOUNT, self::ORDER));
    }

    public function testAChangeToTheSellerDetailsAppliesToTheNextDownload(): void
    {
        $pdfs = $this->pdfs(seller: false);
        self::assertFalse($pdfs->available());
        $this->sellerStore->save(['name' => 'Paxofi Technologies Ltd', 'address' => 'Lagos', 'rc' => '', 'tin' => '1', 'vat' => '', 'email' => ''], 'staff', new \DateTimeImmutable());

        self::assertTrue($pdfs->available());
    }

    public function testCustomersAreLimitedToThirtyDownloadsPerTenMinutes(): void
    {
        $pdfs = $this->pdfs();
        for ($i = 0; $i < InvoicePdfs::CUSTOMER_DOWNLOADS; ++$i) {
            $pdfs->customerCreditNote(self::ACCOUNT, self::NOTE);
        }

        try {
            $pdfs->customerInvoice(self::ACCOUNT, self::ORDER);
            self::fail('not throttled');
        } catch (InvoicePdfRefused $e) {
            self::assertSame(InvoicePdfRefused::THROTTLED, $e->reason);
            self::assertSame(InvoicePdfs::CUSTOMER_WINDOW_SECONDS, $e->retryAfter);
        }
        self::assertArrayHasKey('invoice-pdf:' . self::ACCOUNT, $this->limiter->hits);
    }

    public function testStaffDownloadsAreAuditedOncePerDocumentPerFiveMinutes(): void
    {
        $pdfs = $this->pdfs();
        $pdfs->staffInvoice(self::SUPPORT, self::ORDER, AuditFixtures::client());
        $pdfs->staffInvoice(self::SUPPORT, self::ORDER, AuditFixtures::client());
        $pdfs->staffCreditNote(self::SUPPORT, self::NOTE, AuditFixtures::client());

        self::assertSame([self::ORDER, null, self::ORDER, null, self::NOTE, null], $this->store->asked, 'staff read any account');
        $invoices = array_values(array_filter($this->log->events, static fn ($e): bool => $e->type === AuditEventType::INVOICE_DOWNLOADED));
        $notes = array_values(array_filter($this->log->events, static fn ($e): bool => $e->type === AuditEventType::CREDIT_NOTE_DOWNLOADED));
        self::assertCount(1, $invoices);
        self::assertSame(['subject' => self::SUPPORT, 'invoice' => self::invoice()->id], $invoices[0]->details);
        self::assertCount(1, $notes);
        self::assertSame(['subject' => self::SUPPORT, 'credit_note' => self::NOTE], $notes[0]->details);
        self::assertSame(3, $this->limiter->hits['admin-orders:' . self::SUPPORT]);
    }

    public function testStaffWithoutCustomerViewAreRefusedBeforeAnyRead(): void
    {
        try {
            $this->pdfs()->staffInvoice(self::CATALOGUE, self::ORDER, AuditFixtures::client());
            self::fail('not refused');
        } catch (StaffPermissionDenied) {
        }
        self::assertSame([], $this->store->asked);
    }

    public function testSellerDetailsAreCheckedBeforeUse(): void
    {
        self::assertNull(SellerDetails::fromSettings(['name' => 'Paxofi', 'address' => 'Lagos']), 'the TIN is required');
        self::assertNull(SellerDetails::fromSettings(['name' => "Paxofi\x07", 'address' => 'Lagos', 'tin' => '1']), 'no control characters');
        self::assertNull(SellerDetails::fromSettings(['name' => 'Paxofi', 'address' => 'Lagos', 'tin' => '1', 'email' => 'not an email']));
        self::assertNull(SellerDetails::fromSettings(['name' => 'Paxofi', 'address' => 'a|b|c|d|e|f', 'tin' => '1']), 'at most five address lines');
        $seller = SellerDetails::fromSettings(['name' => ' Paxofi ', 'address' => 'Line 1| |Lagos', 'tin' => '1', 'rc' => '']);
        self::assertNotNull($seller);
        self::assertSame(['Paxofi', ['Line 1', 'Lagos'], null], [$seller->name, $seller->address, $seller->rcNumber]);
    }

    private function pdfs(bool $seller = true): InvoicePdfs
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $trail = AuditFixtures::trail($this->log);

        $this->sellerStore = new InMemorySellerDetailsStore($seller ? [
                'name' => 'Paxofi Technologies Ltd',
                'address' => '12 Example Street|Lagos',
                'rc' => '1234567',
                'tin' => '12345678-0001',
                'vat' => '',
                'email' => 'billing@example.test',
            ] : null);

        return new InvoicePdfs(
            $this->store,
            $this->sellerStore,
            $this->limiter,
            new StaffAuthorizer($directory, $trail),
            $trail,
        );
    }

    /** @param \Closure(): mixed $call */
    private function expectRefusal(string $reason, \Closure $call): void
    {
        try {
            $call();
            self::fail('not refused');
        } catch (InvoicePdfRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    /**
     * @param list<InvoiceLine>|null $lines
     * @param list<string> $creditNotes
     */
    private static function invoice(string $status = 'paid', ?InvoicePayment $payment = new InvoicePayment(new \DateTimeImmutable('2026-03-02 10:00:00 UTC'), 'paystack', 'PXC-0123456789ABCDEFGHJKMNPQRS'), ?array $lines = null, array $creditNotes = ['CN-2026-000003']): InvoiceDocument
    {
        return new InvoiceDocument(
            'f1000000000000000000000000000001',
            'PXC-2026-000042',
            $status,
            'NGN',
            100_000_000,
            7_500_000,
            107_500_000,
            'VAT',
            750,
            'NG',
            new \DateTimeImmutable('2026-03-01 09:00:00 UTC'),
            new \DateTimeImmutable('2026-03-08 09:00:00 UTC'),
            'ORD-2026-000042',
            self::billTo(),
            $lines ?? [new InvoiceLine('Domain registration: example.ng (1 year)', 100_000_000, 7_500_000, 107_500_000)],
            $payment,
            $creditNotes,
        );
    }

    private static function creditNote(): CreditNoteDocument
    {
        return new CreditNoteDocument(
            self::NOTE,
            'CN-2026-000003',
            'NGN',
            10_000_000,
            750_000,
            0,
            10_750_000,
            new \DateTimeImmutable('2026-03-05 12:00:00 UTC'),
            'PXC-2026-000042',
            new \DateTimeImmutable('2026-03-01 09:00:00 UTC'),
            'VAT',
            750,
            'NG',
            self::billTo(),
            'Customer request',
            'gateway',
        );
    }

    private static function billTo(): BillTo
    {
        return new BillTo('Ada Obi', 'Obi Ventures', '1 Allen Avenue', null, 'Ikeja', 'Lagos', '100001', 'NG', '01234567-0001');
    }
}

final class FakeDocumentStore implements InvoiceDocumentStore
{
    public ?InvoiceDocument $invoice = null;
    public ?CreditNoteDocument $note = null;
    /** @var list<?string> the IDs and accounts asked for, in order */
    public array $asked = [];

    public function invoiceForOrder(string $orderId, ?string $accountId): ?InvoiceDocument
    {
        array_push($this->asked, $orderId, $accountId);

        return $this->invoice;
    }

    public function creditNote(string $creditNoteId, ?string $accountId): ?CreditNoteDocument
    {
        array_push($this->asked, $creditNoteId, $accountId);

        return $this->note;
    }
}
