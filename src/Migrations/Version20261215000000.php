<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Itspirit\JobRunnerBundle\Run\RunRepository;

/**
 * Index table of the runs (definition, owner, creation, chain - ADR-0019),
 * filled from the existing runs. New installations get it from the
 * installer, which marks this migration as done.
 */
final class Version20261215000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Job Runner: index table job_runner_run';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        foreach ([...RunRepository::indexTableSql(), ...RunRepository::backfillSql()] as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS '.RunRepository::INDEX_TABLE);
    }
}
