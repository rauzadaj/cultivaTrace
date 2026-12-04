<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Negative gate proof only. This branch must never be merged. */
final class Version20261204000000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        throw new \RuntimeException('ISSUE-257 NEGATIVE PROOF: migration must block delivery.');
    }

    public function down(Schema $schema): void
    {
        throw new \RuntimeException('ISSUE-257 NEGATIVE PROOF: not a real migration.');
    }
}
