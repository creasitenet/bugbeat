<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Per-monitor Telegram alert settings. Defaults preserve the previous
 * behaviour: every DOWN / RECOVERED transition is sent to the global chat.
 */
final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add per-monitor Telegram alert settings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE monitors ADD telegram_enabled BOOLEAN DEFAULT TRUE NOT NULL');
        $this->addSql('ALTER TABLE monitors ADD telegram_chat_id VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE monitors ADD alert_on_down BOOLEAN DEFAULT TRUE NOT NULL');
        $this->addSql('ALTER TABLE monitors ADD alert_on_recovered BOOLEAN DEFAULT TRUE NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE monitors DROP telegram_enabled');
        $this->addSql('ALTER TABLE monitors DROP telegram_chat_id');
        $this->addSql('ALTER TABLE monitors DROP alert_on_down');
        $this->addSql('ALTER TABLE monitors DROP alert_on_recovered');
    }
}
