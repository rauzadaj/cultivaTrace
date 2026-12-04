<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\HarvestRecord;
use App\Entity\Plant;
use App\Entity\User;
use App\Enum\PlantStatus;
use App\Repository\PlantEventRepository;
use App\Service\HarvestWorkflowService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class HarvestWorkflowServiceTest extends TestCase
{
    private HarvestWorkflowService $service;
    /** @var EntityManagerInterface&MockObject */
    private EntityManagerInterface $em;
    /** @var PlantEventRepository&MockObject */
    private PlantEventRepository $eventRepository;

    protected function setUp(): void
    {
        $this->em              = $this->createMock(EntityManagerInterface::class);
        $this->eventRepository = $this->createMock(PlantEventRepository::class);
        $this->service         = new HarvestWorkflowService($this->em, $this->eventRepository);
    }

    private function activePlant(): Plant
    {
        $plant = new Plant();
        $plant->setTenantId(Uuid::v4());
        $plant->setStage(\App\Enum\PlantStage::FLOWERING);

        return $plant;
    }

    public function testMissingGrossWeightThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/grossWeightG.*required/');

        $this->service->harvest($this->activePlant(), new User(), ['netWeightG' => '50.00']);
    }

    public function testMissingNetWeightThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/netWeightG.*required/');

        $this->service->harvest($this->activePlant(), new User(), ['grossWeightG' => '100.00']);
    }

    public function testZeroGrossWeightThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/grossWeightG.*strictly positive/');

        $this->service->harvest($this->activePlant(), new User(), ['grossWeightG' => 0, 'netWeightG' => 0]);
    }

    public function testNegativeGrossWeightThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/grossWeightG.*strictly positive/');

        $this->service->harvest($this->activePlant(), new User(), ['grossWeightG' => '-10.00', 'netWeightG' => '5.00']);
    }

    public function testZeroNetWeightThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/netWeightG.*strictly positive/');

        $this->service->harvest($this->activePlant(), new User(), ['grossWeightG' => '100.00', 'netWeightG' => 0]);
    }

    public function testNetWeightExceedsGrossWeightThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/[Nn]et weight.*exceed.*gross/');

        $this->service->harvest($this->activePlant(), new User(), ['grossWeightG' => '80.00', 'netWeightG' => '100.00']);
    }

    public function testNonNumericWeightThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/strictly positive/');

        $this->service->harvest($this->activePlant(), new User(), ['grossWeightG' => 'abc', 'netWeightG' => '50.00']);
    }

    public function testNetExceedingGrossByOneCentThrowsBeforeTransaction(): void
    {
        $this->em->expects(self::never())->method('beginTransaction');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Net weight cannot exceed gross weight');

        $this->service->harvest($this->activePlant(), new User(), [
            'grossWeightG' => '10000000.01',
            'netWeightG' => '10000000.02',
        ]);
    }

    public function testExcessScaleIsRejectedBeforeTransaction(): void
    {
        $this->em->expects(self::never())->method('beginTransaction');
        $this->expectException(\InvalidArgumentException::class);

        $this->service->harvest($this->activePlant(), new User(), [
            'grossWeightG' => '1.001',
            'netWeightG' => '1.00',
        ]);
    }

    public function testJsonFloatWithHiddenExcessPrecisionIsRejected(): void
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode('{"grossWeightG":1.2300000000000002,"netWeightG":"1.00"}', true, 512, JSON_THROW_ON_ERROR);
        self::assertIsFloat($payload['grossWeightG']);
        $this->em->expects(self::never())->method('beginTransaction');
        $this->expectException(\InvalidArgumentException::class);

        $this->service->harvest($this->activePlant(), new User(), $payload);
    }

    public function testHarvestOnInactivePlantThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $plant = $this->activePlant();
        $plant->setStatus(PlantStatus::HARVESTED);

        $this->service->harvest($plant, new User(), ['grossWeightG' => '100.00', 'netWeightG' => '80.00']);
    }

    public function testValidHarvestReturnsRecord(): void
    {
        $this->em->expects(self::once())->method('beginTransaction');
        $this->em->expects(self::once())->method('persist');
        $this->em->expects(self::once())->method('flush');
        $this->em->expects(self::once())->method('commit');
        $this->eventRepository->expects(self::once())->method('appendEvent');

        $result = $this->service->harvest(
            $this->activePlant(),
            new User(),
            ['grossWeightG' => '120.5', 'netWeightG' => '95.2'],
        );

        self::assertInstanceOf(HarvestRecord::class, $result);
        self::assertSame('120.5', $result->getGrossWeightG());
        self::assertSame('95.2', $result->getNetWeightG());
    }
}
