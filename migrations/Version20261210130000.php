<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Per-project alert settings. Defaults preserve the pre-V2 behaviour: new
 * issues alert at error level, regressions stay silent until enabled.
 */
final class Version20261210130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add per-project Telegram alert settings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE projects ADD telegram_enabled BOOLEAN DEFAULT TRUE NOT NULL');
        $this->addSql('ALTER TABLE projects ADD telegram_chat_id VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE projects ADD alert_on_new BOOLEAN DEFAULT TRUE NOT NULL');
        $this->addSql('ALTER TABLE projects ADD alert_on_regression BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql('ALTER TABLE projects ADD alert_min_level SMALLINT DEFAULT 8 NOT NULL');
        $this->addSql('ALTER TABLE projects ADD alert_threshold_count INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE projects DROP telegram_enabled');
        $this->addSql('ALTER TABLE projects DROP telegram_chat_id');
        $this->addSql('ALTER TABLE projects DROP alert_on_new');
        $this->addSql('ALTER TABLE projects DROP alert_on_regression');
        $this->addSql('ALTER TABLE projects DROP alert_min_level');
        $this->addSql('ALTER TABLE projects DROP alert_threshold_count');
    }
}
