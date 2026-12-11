<?php

declare(strict_types=1);

namespace App\Service\Telegram;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Project;
use App\Service\Issue\IssueLevel;
use Psr\Log\LoggerInterface;

/**
 * Sends Telegram alerts according to the project's alert settings: new issue,
 * regression, minimum level, optional volume threshold and chat override.
 */
final class IssueAlerter
{
    public function __construct(
        private readonly TelegramChannel $telegram,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onNewIssue(Project $project, Issue $issue, Event $event): void
    {
        if ($issue->isMuted()) {
            return;
        }
        if (!$project->isTelegramEnabled() || !$project->isAlertOnNew()) {
            return;
        }
        if ($event->getLevel() < $project->getAlertMinLevel()) {
            return;
        }

        $this->send($project, $issue, $this->buildMessage($project, $issue, $event, '1st occurrence'));
    }

    public function onReopenedIssue(Project $project, Issue $issue, Event $event): void
    {
        if ($issue->isMuted()) {
            return;
        }
        if (!$project->isTelegramEnabled() || !$project->isAlertOnRegression()) {
            return;
        }
        if ($event->getLevel() < $project->getAlertMinLevel()) {
            return;
        }

        $this->send($project, $issue, $this->buildMessage($project, $issue, $event, 'reopened'));
    }

    public function onThreshold(Project $project, Issue $issue, Event $event): void
    {
        if ($issue->isMuted()) {
            return;
        }
        if (!$project->isTelegramEnabled()) {
            return;
        }
        $threshold = $project->getAlertThresholdCount();
        if ($threshold === null || $issue->getCount() < $threshold) {
            return;
        }
        if ($event->getLevel() < $project->getAlertMinLevel()) {
            return;
        }

        $this->send($project, $issue, $this->buildMessage($project, $issue, $event, sprintf('%d events', $threshold)));
    }

    private function send(Project $project, Issue $issue, string $text): void
    {
        try {
            $this->telegram->notify($text, $project->getTelegramChatId());
        } catch (\Throwable $e) {
            $this->logger->warning('IssueAlerter: notify failed', [
                'project_id' => $project->getId(),
                'issue_id' => $issue->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function buildMessage(Project $project, Issue $issue, Event $event, string $state): string
    {
        return sprintf(
            "[errors] %s in %s\n*%s*\n`%s`\n_Issue %s — %s_",
            IssueLevel::label($event->getLevel()),
            TelegramChannel::escape($project->getName()),
            TelegramChannel::escape($issue->getTitle()),
            TelegramChannel::escape($issue->getCulprit() ?? '(no culprit)'),
            $issue->getId(),
            $state,
        );
    }
}
