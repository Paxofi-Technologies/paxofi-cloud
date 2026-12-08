<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Provider\Http;

use PaxofiCloud\Integration\Provider\Http\ResponseShape;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md GO-10, GO-T9: names and types, never values. */
final class ResponseShapeTest extends TestCase
{
    public function testDescribesNamesAndTypesOnly(): void
    {
        $body = '{"balance":1500.25,"currency":"QQNAIRA","active":true,"note":null,"items":[{"tld":"zzext","price":"3500"},{"tld":"yyext"}],"big":123456789012345678901234567890}';

        $shape = ResponseShape::of($body);

        self::assertSame('{balance:number,currency:string,active:bool,note:null,items:list[2]<{tld:string,price:string}>,big:string}', $shape);
        foreach (['1500', 'QQNAIRA', '3500', 'zzext', 'yyext', '1234567890'] as $value) {
            self::assertStringNotContainsString($value, (string) $shape, 'no value is ever kept');
        }
    }

    public function testNonJsonIsNull(): void
    {
        self::assertNull(ResponseShape::of(''));
        self::assertNull(ResponseShape::of('   '));
        self::assertNull(ResponseShape::of('<html><body>Login</body></html>'));
        self::assertNull(ResponseShape::of('{"a":'));
    }

    public function testScalarsAndEmptyContainers(): void
    {
        self::assertSame('string', ResponseShape::of('"secret value"'));
        self::assertSame('number', ResponseShape::of('42'));
        self::assertSame('list[0]', ResponseShape::of('[]'));
        self::assertSame('{}', ResponseShape::of('{}'));
    }

    public function testFieldNamesAreCutAndCleaned(): void
    {
        $long = str_repeat('a', 60);
        $shape = (string) ResponseShape::of(json_encode([$long => 1, 'we:ird name' => 2, "ünï" => 3, '' => 4], JSON_THROW_ON_ERROR));

        self::assertSame('{' . str_repeat('a', 40) . ':number,we?ird?name:number,??n??:number,?:number}', $shape);
        self::assertMatchesRegularExpression('/^[ -~]+$/', $shape);
    }

    public function testNestingAndFieldCountAreBounded(): void
    {
        self::assertSame('{a:{b:{c:{d:{e:{f:{...1}}}}}}}', ResponseShape::of('{"a":{"b":{"c":{"d":{"e":{"f":{"g":{"h":1}}}}}}}}'));
        self::assertSame('list[1]<list[1]<list[1]<list[1]<list[1]<list[1]<list[1]>>>>>>', ResponseShape::of('[[[[[[[[1]]]]]]]]'));

        $many = [];
        for ($i = 0; $i < 45; $i++) {
            $many['f' . $i] = $i;
        }
        $shape = (string) ResponseShape::of(json_encode($many, JSON_THROW_ON_ERROR));
        self::assertStringEndsWith('f39:number,...+5}', $shape);
        self::assertStringNotContainsString('f40', $shape);
    }

    public function testTheWholeShapeIsCappedAt4000Characters(): void
    {
        $wide = [];
        for ($i = 0; $i < 40; $i++) {
            $inner = [];
            for ($j = 0; $j < 40; $j++) {
                $inner[str_repeat('n', 30) . $j] = 'x';
            }
            $wide['k' . $i] = $inner;
        }
        $shape = (string) ResponseShape::of(json_encode($wide, JSON_THROW_ON_ERROR));

        self::assertSame(ResponseShape::MAX_LENGTH, strlen($shape));
        self::assertStringEndsWith('...', $shape);
    }

    public function testTooDeepJsonIsNotJson(): void
    {
        self::assertNull(ResponseShape::of(str_repeat('[', 100) . str_repeat(']', 100)));
    }
}
