<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Issue merge history: merged issues keep their identity so they can be
 * unmerged later, while their occurrences move to the target issue.
 */
final class Version20261211170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add issue merge/unmerge tracking';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issues ADD merged_into_id UUID DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_issues_merged_into ON issues (merged_into_id)');
        $this->addSql('ALTER TABLE issues ADD CONSTRAINT fk_issues_merged_into FOREIGN KEY (merged_into_id) REFERENCES issues (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE events ADD merged_from_id UUID DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_events_merged_from ON events (merged_from_id)');
        $this->addSql('ALTER TABLE events ADD CONSTRAINT fk_events_merged_from FOREIGN KEY (merged_from_id) REFERENCES issues (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE events DROP CONSTRAINT fk_events_merged_from');
        $this->addSql('DROP INDEX idx_events_merged_from');
        $this->addSql('ALTER TABLE events DROP merged_from_id');
        $this->addSql('ALTER TABLE issues DROP CONSTRAINT fk_issues_merged_into');
        $this->addSql('DROP INDEX idx_issues_merged_into');
        $this->addSql('ALTER TABLE issues DROP merged_into_id');
    }
}
