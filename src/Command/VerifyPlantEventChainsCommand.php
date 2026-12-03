<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\HashChainService;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:audit:verify-plant-events', description: 'Verify the stored PlantEvent chains across all tenants.')]
final class VerifyPlantEventChainsCommand extends Command
{
    private const PAGE_SIZE = 200;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly HashChainService $hashChain,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->entityManager->getFilters()->isEnabled('tenant_filter')) {
            $output->writeln('Audit refused: the tenant filter is active.');

            return Command::FAILURE;
        }

        // Discard the identity map so verification always uses the persisted representation.
        $this->entityManager->clear();
        $chains = $failures = $verified = 0;

        foreach ($this->plantIds() as $plantId) {
            ++$chains;
            try {
                $result = $this->hashChain->verify($plantId);
                $verified += $result['checked'];
                if (!$result['valid'] || $result['checked'] === 0) {
                    ++$failures;
                    $output->writeln(sprintf('Unverifiable chain: plant=%s event=%s', $plantId, $result['broken_at'] ?? 'unavailable'));
                }
            } catch (ConversionException | \JsonException | \TypeError) {
                ++$failures;
                $output->writeln(sprintf('Unverifiable chain: plant=%s event=unavailable', $plantId));
            } finally {
                $this->entityManager->clear();
            }
        }

        $output->writeln(sprintf('Chains checked: %d. Unverifiable: %d. Events verified: %d.', $chains, $failures, $verified));

        return $failures === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /** @return iterable<Uuid> */
    private function plantIds(): iterable
    {
        $connection = $this->entityManager->getConnection();
        $after = null;

        do {
            $ids = $connection->createQueryBuilder()
                ->select('DISTINCT plant_id')
                ->from('plant_event')
                ->orderBy('plant_id', 'ASC')
                ->setMaxResults(self::PAGE_SIZE);
            if ($after !== null) {
                $ids->where('plant_id > :after')->setParameter('after', $after, UuidType::NAME);
            }

            $page = $ids->fetchFirstColumn();
            foreach ($page as $id) {
                if (!is_string($id)) {
                    throw new \UnexpectedValueException('Invalid plant identifier in the event journal.');
                }
                $after = \strlen($id) === 16 ? Uuid::fromBinary($id) : Uuid::fromString($id);
                yield $after;
            }
        } while (\count($page) === self::PAGE_SIZE);
    }
}
