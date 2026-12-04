<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\HarvestRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class HarvestRecordTest extends TestCase
{
    public function testNetCannotExceedGrossAtOneCentDifference(): void
    {
        $record = (new HarvestRecord())
            ->setGrossWeightG('10000000.01')
            ->setNetWeightG('10000000.02');

        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($record);

        self::assertCount(1, $violations);
        self::assertSame('netWeightG', $violations[0]->getPropertyPath());
    }

    public function testPrecisionAndScaleAreValidatedBeforePersistence(): void
    {
        $record = (new HarvestRecord())
            ->setGrossWeightG('100000000.00')
            ->setNetWeightG('1.001');

        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($record);
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        self::assertContains('grossWeightG', $paths);
        self::assertContains('netWeightG', $paths);
    }

    public function testRatioUsesExactCentValues(): void
    {
        $record = (new HarvestRecord())
            ->setGrossWeightG('3.00')
            ->setNetWeightG('1.00');

        self::assertSame(33.3, $record->getYieldRatio());
    }
}
