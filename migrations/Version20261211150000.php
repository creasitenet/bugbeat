<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Release-aware resolution: remember the release in which an issue was marked
 * resolved so stale events from older releases do not reopen it.
 */
final class Version20261211150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add release-aware issue resolution';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issues ADD resolution_release VARCHAR(128) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issues DROP resolution_release');
    }
}
