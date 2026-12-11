<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProjectRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: ProjectRepository::class)]
#[ORM\Table(name: 'projects')]
#[ORM\UniqueConstraint(name: 'uniq_projects_slug', columns: ['slug'])]
#[ORM\UniqueConstraint(name: 'uniq_projects_public_key', columns: ['public_key'])]
class Project
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid', unique: true)]
    private string $id;

    #[ORM\Column(length: 120)]
    private string $name = '';

    #[ORM\Column(length: 80)]
    private string $slug = '';

    #[ORM\Column(length: 64)]
    private string $publicKey = '';

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column(name: 'telegram_enabled', options: ['default' => true])]
    private bool $telegramEnabled = true;

    #[ORM\Column(name: 'telegram_chat_id', length: 64, nullable: true)]
    private ?string $telegramChatId = null;

    #[ORM\Column(name: 'alert_on_new', options: ['default' => true])]
    private bool $alertOnNew = true;

    #[ORM\Column(name: 'alert_on_regression', options: ['default' => false])]
    private bool $alertOnRegression = false;

    /** Sentry severity threshold; 8 is ERROR. */
    #[ORM\Column(name: 'alert_min_level', type: Types::SMALLINT, options: ['default' => 8])]
    private int $alertMinLevel = 8;

    #[ORM\Column(name: 'alert_threshold_count', nullable: true)]
    private ?int $alertThresholdCount = null;

    #[ORM\Column(name: 'webhook_enabled', options: ['default' => false])]
    private bool $webhookEnabled = false;

    #[ORM\Column(name: 'webhook_url', length: 2048, nullable: true)]
    private ?string $webhookUrl = null;

    #[ORM\Column(name: 'webhook_secret', length: 128, nullable: true)]
    private ?string $webhookSecret = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->id = Uuid::v7()->toRfc4122();
        $this->publicKey = bin2hex(random_bytes(16));
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): self
    {
        $this->slug = $slug;

        return $this;
    }

    public function getPublicKey(): string
    {
        return $this->publicKey;
    }

    public function rotatePublicKey(): self
    {
        $this->publicKey = bin2hex(random_bytes(16));

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function isTelegramEnabled(): bool
    {
        return $this->telegramEnabled;
    }

    public function setTelegramEnabled(bool $telegramEnabled): self
    {
        $this->telegramEnabled = $telegramEnabled;

        return $this;
    }

    public function getTelegramChatId(): ?string
    {
        return $this->telegramChatId;
    }

    public function setTelegramChatId(?string $telegramChatId): self
    {
        $telegramChatId = $telegramChatId !== null ? trim($telegramChatId) : null;
        $this->telegramChatId = $telegramChatId !== null && $telegramChatId !== ''
            ? mb_substr($telegramChatId, 0, 64)
            : null;

        return $this;
    }

    public function isAlertOnNew(): bool
    {
        return $this->alertOnNew;
    }

    public function setAlertOnNew(bool $alertOnNew): self
    {
        $this->alertOnNew = $alertOnNew;

        return $this;
    }

    public function isAlertOnRegression(): bool
    {
        return $this->alertOnRegression;
    }

    public function setAlertOnRegression(bool $alertOnRegression): self
    {
        $this->alertOnRegression = $alertOnRegression;

        return $this;
    }

    public function getAlertMinLevel(): int
    {
        return $this->alertMinLevel;
    }

    public function setAlertMinLevel(int $alertMinLevel): self
    {
        $this->alertMinLevel = $alertMinLevel;

        return $this;
    }

    public function getAlertThresholdCount(): ?int
    {
        return $this->alertThresholdCount;
    }

    public function setAlertThresholdCount(?int $alertThresholdCount): self
    {
        $this->alertThresholdCount = $alertThresholdCount !== null && $alertThresholdCount > 0
            ? $alertThresholdCount
            : null;

        return $this;
    }

    public function isWebhookEnabled(): bool
    {
        return $this->webhookEnabled;
    }

    public function setWebhookEnabled(bool $webhookEnabled): self
    {
        $this->webhookEnabled = $webhookEnabled;

        return $this;
    }

    public function getWebhookUrl(): ?string
    {
        return $this->webhookUrl;
    }

    public function setWebhookUrl(?string $webhookUrl): self
    {
        $webhookUrl = $webhookUrl !== null ? trim($webhookUrl) : null;
        $this->webhookUrl = $webhookUrl !== null && $webhookUrl !== ''
            ? mb_substr($webhookUrl, 0, 2048)
            : null;

        return $this;
    }

    public function getWebhookSecret(): ?string
    {
        return $this->webhookSecret;
    }

    public function setWebhookSecret(?string $webhookSecret): self
    {
        $webhookSecret = $webhookSecret !== null ? trim($webhookSecret) : null;
        $this->webhookSecret = $webhookSecret !== null && $webhookSecret !== ''
            ? mb_substr($webhookSecret, 0, 128)
            : null;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
