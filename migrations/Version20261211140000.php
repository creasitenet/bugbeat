<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Optional generic webhook destination for projects and monitors. Telegram and
 * webhook delivery are independent; both can be enabled at the same time.
 */
final class Version20261211140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add generic webhook alert destinations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE projects ADD webhook_enabled BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql('ALTER TABLE projects ADD webhook_url VARCHAR(2048) DEFAULT NULL');
        $this->addSql('ALTER TABLE projects ADD webhook_secret VARCHAR(128) DEFAULT NULL');
        $this->addSql('ALTER TABLE monitors ADD webhook_enabled BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql('ALTER TABLE monitors ADD webhook_url VARCHAR(2048) DEFAULT NULL');
        $this->addSql('ALTER TABLE monitors ADD webhook_secret VARCHAR(128) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE projects DROP webhook_enabled');
        $this->addSql('ALTER TABLE projects DROP webhook_url');
        $this->addSql('ALTER TABLE projects DROP webhook_secret');
        $this->addSql('ALTER TABLE monitors DROP webhook_enabled');
        $this->addSql('ALTER TABLE monitors DROP webhook_url');
        $this->addSql('ALTER TABLE monitors DROP webhook_secret');
    }
}
