<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Denormalized tag search string for the latest event, plus a cheap way to
 * filter issues by `key=value` without scanning every event payload.
 */
final class Version20261211160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add latest-event tag search to issues';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issues ADD tags_search TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issues DROP tags_search');
    }
}
