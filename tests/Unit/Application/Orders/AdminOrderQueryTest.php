<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Orders;

use PaxofiCloud\Application\Orders\AdminOrderQuery;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Staff order search input (payments PY-21, PT-33, PT-35, PT-36). */
final class AdminOrderQueryTest extends TestCase
{
    public function testNoInputIsEveryOrder(): void
    {
        $query = AdminOrderQuery::from([]);

        self::assertNull($query->status);
        self::assertFalse($query->attention);
        self::assertNull($query->searchKind);
        self::assertNull($query->beforePlacedAt);
        self::assertSame([], $query->filters());
    }

    public function testStatusAndAttentionBecomeFixedCodes(): void
    {
        $query = AdminOrderQuery::from(['status' => 'pending_payment', 'attention' => '1', 'q' => '']);

        self::assertSame(OrderStatus::PendingPayment, $query->status);
        self::assertTrue($query->attention);
        self::assertSame(['status' => 'pending_payment', 'attention' => 'yes'], $query->filters());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function terms(): iterable
    {
        yield 'order number' => ['pxo-2026-000042', AdminOrderQuery::SEARCH_ORDER_NUMBER, 'PXO-2026-000042'];
        yield 'invoice number' => [' PXC-2026-000042 ', AdminOrderQuery::SEARCH_INVOICE_NUMBER, 'PXC-2026-000042'];
        yield 'payment reference' => ['PXC-01JEXAMP00000000000000000Z', AdminOrderQuery::SEARCH_PAYMENT_REFERENCE, 'PXC-01JEXAMP00000000000000000Z'];
        yield 'id' => ['D1000000000000000000000000000001', AdminOrderQuery::SEARCH_ID, 'd1000000000000000000000000000001'];
        yield 'email' => ['Alice@Example.TEST', AdminOrderQuery::SEARCH_EMAIL, hash('sha256', 'alice@example.test')];
    }

    #[DataProvider('terms')]
    public function testASearchTermIsRecognisedExactly(string $q, string $kind, string $value): void
    {
        $query = AdminOrderQuery::from(['q' => $q]);

        self::assertSame($kind, $query->searchKind);
        self::assertSame($value, $query->searchValue);
        self::assertSame(['search' => $kind], $query->filters(), 'only the kind of term is ever recorded (PT-35)');
    }

    public function testTheEmailAddressItselfIsNotKept(): void
    {
        $query = AdminOrderQuery::from(['q' => 'alice@example.test']);

        self::assertStringNotContainsString('alice', var_export($query, true));
    }

    public function testACursorRoundTrips(): void
    {
        $cursor = AdminOrderQuery::cursor('2026-10-31 10:00:00.123456', 'd1000000000000000000000000000001');
        $query = AdminOrderQuery::from(['before' => $cursor]);

        self::assertSame('2026-10-31T10:00:00.123456_d1000000000000000000000000000001', $cursor);
        self::assertSame('2026-10-31 10:00:00.123456', $query->beforePlacedAt);
        self::assertSame('d1000000000000000000000000000001', $query->beforeId);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'unknown key' => [['sort' => 'total'], 'unknown'];
        yield 'unknown status' => [['status' => 'paid OR 1=1'], 'status'];
        yield 'array status' => [['status' => ['paid']], 'status'];
        yield 'attention other than 1' => [['attention' => 'true'], 'attention'];
        yield 'partial order number' => [['q' => 'PXO-2026'], 'q'];
        yield 'wildcard' => [['q' => '%'], 'q'];
        yield 'name' => [['q' => 'Alice'], 'q'];
        yield 'bad email' => [['q' => 'alice@'], 'q'];
        yield 'too long' => [['q' => str_repeat('a', 255)], 'q'];
        yield 'bad cursor' => [['before' => "2026-10-31T10:00:00.000000_d1' OR 1=1"], 'before'];
        yield 'impossible date' => [['before' => '2026-13-45T10:00:00.000000_d1000000000000000000000000000001'], 'before'];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('refused')]
    public function testAnythingElseIsRefused(array $input, string $field): void
    {
        try {
            AdminOrderQuery::from($input);
            self::fail('accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertSame($field, $e->getMessage());
        }
    }
}
