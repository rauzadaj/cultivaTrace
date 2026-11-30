<?php

namespace App\Tests\Compliance\CTLS;

use App\Compliance\CTLS\Normalization\CtlsValueNormalizer;
use PHPUnit\Framework\TestCase;

final class CtlsValueNormalizerTest extends TestCase
{
    public function testItNormalizesTheReportingPeriod(): void
    {
        $normalizer = new CtlsValueNormalizer();

        self::assertSame([
            'year' => '2026',
            'month' => '03',
        ], $normalizer->normalizePeriod('2026-03'));
    }

    public function testItRejectsAnInvalidReportingPeriod(): void
    {
        $normalizer = new CtlsValueNormalizer();

        $this->expectException(\InvalidArgumentException::class);
        $normalizer->normalizePeriod('2026/03');
    }

    public function testItDetectsBlankRows(): void
    {
        $normalizer = new CtlsValueNormalizer();

        self::assertTrue($normalizer->isBlankRow([
            'Plant ID' => '',
            'Notes' => '  ',
        ]));
    }

    public function testItPreservesAnExactDecimalArea(): void
    {
        $normalizer = new CtlsValueNormalizer();

        self::assertSame('120.50', $normalizer->normalizeRequiredDecimal('120.50', 'Licensed growing area'));
        self::assertSame('0.01', $normalizer->normalizeRequiredDecimal('0.01', 'Licensed growing area'));
        self::assertSame('120.00', $normalizer->normalizeRequiredDecimal(120, 'Licensed growing area'));
    }

    public function testItRejectsAreaPrecisionThatWouldRequireRounding(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new CtlsValueNormalizer())->normalizeRequiredDecimal('1.235', 'Licensed growing area');
    }

    public function testItRejectsBinaryFloatBeforePrecisionCanBeLost(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new CtlsValueNormalizer())->normalizeRequiredDecimal(1.2300000000000002, 'Licensed growing area');
    }
}
