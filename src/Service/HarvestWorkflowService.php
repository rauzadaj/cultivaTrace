<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\HarvestRecord;
use App\Entity\Plant;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use App\Enum\PlantStage;
use App\Enum\PlantStatus;
use App\Repository\PlantEventRepository;
use App\ValueObject\HarvestWeight;
use Doctrine\ORM\EntityManagerInterface;

final readonly class HarvestWorkflowService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PlantEventRepository $eventRepository,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function harvest(Plant $plant, User $user, array $payload): HarvestRecord
    {
        if (!$plant->isActive()) {
            throw new \InvalidArgumentException(sprintf(
                'Plant cannot be archived (current status: %s)',
                $plant->getStatus()->value,
            ));
        }

        // Enforce forward-only stage rule: harvest is only allowed from FLOWERING
        if ($plant->getStage() !== PlantStage::FLOWERING) {
            throw new \InvalidArgumentException(sprintf(
                'Harvest is only possible from stage "%s" (current stage: "%s").',
                PlantStage::FLOWERING->value,
                $plant->getStage()->value,
            ));
        }

        $grossWeight = $payload['grossWeightG'] ?? null;
        $netWeight = $payload['netWeightG'] ?? null;
        $harvestedAt = (string) ($payload['harvestedAt'] ?? date('Y-m-d'));
        $notes = isset($payload['notes']) ? (string) $payload['notes'] : null;

        if ($grossWeight === null || $netWeight === null) {
            throw new \InvalidArgumentException('grossWeightG and netWeightG are required');
        }

        try {
            $gross = is_string($grossWeight) || is_int($grossWeight)
                ? HarvestWeight::fromString((string) $grossWeight)
                : null;
        } catch (\InvalidArgumentException) {
            $gross = null;
        }
        if ($gross === null || $gross->cents() <= 0) {
            throw new \InvalidArgumentException('grossWeightG must be a strictly positive number');
        }

        try {
            $net = is_string($netWeight) || is_int($netWeight)
                ? HarvestWeight::fromString((string) $netWeight)
                : null;
        } catch (\InvalidArgumentException) {
            $net = null;
        }
        if ($net === null || $net->cents() <= 0) {
            throw new \InvalidArgumentException('netWeightG must be a strictly positive number');
        }

        if ($net->compareTo($gross) > 0) {
            throw new \InvalidArgumentException('Net weight cannot exceed gross weight');
        }

        $this->entityManager->beginTransaction();

        try {
            // Pessimistic write lock prevents double-harvest under concurrent requests
            $this->entityManager->lock($plant, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($plant);

            // Re-check status inside the lock in case a concurrent request harvested first
            if (!$plant->isActive()) {
                throw new \InvalidArgumentException('This plant has already been harvested or destroyed.');
            }

            $harvest = new HarvestRecord();
            $harvest->setPlant($plant);
            $harvest->setTenantId($plant->getTenantId());
            $harvest->setGrossWeightG((string) $grossWeight);
            $harvest->setNetWeightG((string) $netWeight);
            $harvest->setHarvestedAt(new \DateTimeImmutable($harvestedAt));
            $harvest->setHarvestedBy($user);
            $harvest->setNotes($notes);
            $this->entityManager->persist($harvest);

            $plant->setStatus(PlantStatus::HARVESTED);
            $plant->setStage(PlantStage::HARVEST);

            $this->eventRepository->appendEvent(
                plant: $plant,
                eventType: 'harvest',
                user: $user,
                payload: [
                    'grossWeightG' => $grossWeight,
                    'netWeightG' => $netWeight,
                    'harvestedAt' => $harvestedAt,
                    'yieldRatio' => $harvest->getYieldRatio(),
                ],
                notes: $notes,
            );

            $this->entityManager->flush();
            $this->entityManager->commit();

            return $harvest;
        } catch (\Throwable $exception) {
            $this->entityManager->rollback();
            throw $exception;
        }
    }
}
