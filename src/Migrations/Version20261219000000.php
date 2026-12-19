<?php

declare(strict_types=1);

namespace Itspirit\JobRunnerBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Itspirit\JobRunnerBundle\Run\RunRepository;

/**
 * State of the report of a run's end and the previous run of follow-up jobs
 * in the index table, the table of uploads (ADR-0023). New installations get
 * both from the installer, which marks this migration as done.
 */
final class Version20261219000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Job Runner: report state of runs, uploads table';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // the table of uploads (and the index table, if an installation skipped the first migration)
        foreach (RunRepository::indexTableSql() as $sql) {
            $this->addSql($sql);
        }
        foreach ([...RunRepository::upgradeSql($this->connection), ...RunRepository::backfillSql()] as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS '.RunRepository::UPLOAD_TABLE);
        $this->addSql('ALTER TABLE '.RunRepository::INDEX_TABLE.' DROP KEY previous, DROP KEY report, DROP previous, DROP reportClaimed, DROP reportDone, DROP reportAttempts, DROP reportParts');
    }
}
