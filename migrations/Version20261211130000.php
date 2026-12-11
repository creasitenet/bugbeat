<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Time-based issue mute. A null value means the issue is not muted; expiry is
 * evaluated at read time so no scheduled job is required.
 */
final class Version20261211130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add time-based issue muting';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issues ADD muted_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issues DROP muted_until');
    }
}
