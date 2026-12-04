<?php

declare(strict_types=1);

namespace App\Tests\Unit\ValueObject;

use App\ValueObject\HarvestWeight;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HarvestWeightTest extends TestCase
{
    public function testExactParsingComparisonAndFormatting(): void
    {
        $lower = HarvestWeight::fromString('10000000.01');
        $higher = HarvestWeight::fromString('10000000.02');

        self::assertSame(1000000001, $lower->cents());
        self::assertSame(-1, $lower->compareTo($higher));
        self::assertSame('10000000.01', $lower->toDecimalString());
        self::assertSame('100000000.03', HarvestWeight::formatCents(10000000003));
        self::assertSame('99999999.99', HarvestWeight::fromString('99999999.99')->toDecimalString());
    }

    #[DataProvider('invalidValues')]
    public function testRejectsValuesNotRepresentableByNumericTenTwo(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        HarvestWeight::fromString($value);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidValues(): iterable
    {
        yield 'three decimals' => ['1.001'];
        yield 'above column precision' => ['100000000.00'];
        yield 'exponent' => ['1e3'];
        yield 'negative' => ['-1.00'];
        yield 'non number' => ['abc'];
    }

    public function testRatioRoundsHalfUpToOneDecimalWithoutFloatDivision(): void
    {
        self::assertSame(33.3, HarvestWeight::fromString('1.00')->yieldRatio(HarvestWeight::fromString('3.00')));
        self::assertSame(12.5, HarvestWeight::fromString('1.00')->yieldRatio(HarvestWeight::fromString('8.00')));
        self::assertSame(0.1, HarvestWeight::fromString('0.01')->yieldRatio(HarvestWeight::fromString('20.00')));
        self::assertSame(0.0, HarvestWeight::fromString('0.00')->yieldRatio(HarvestWeight::fromString('0.00')));
    }

    public function testExactSumCanExceedOneDatabaseRow(): void
    {
        self::assertSame('0.03', HarvestWeight::formatCents(HarvestWeight::sumCents([
            HarvestWeight::fromString('0.01'),
            HarvestWeight::fromString('0.02'),
        ])));
        self::assertSame('100000000.01', HarvestWeight::formatCents(HarvestWeight::sumCents([
            HarvestWeight::fromString('99999999.99'),
            HarvestWeight::fromString('0.02'),
        ])));
    }
}
