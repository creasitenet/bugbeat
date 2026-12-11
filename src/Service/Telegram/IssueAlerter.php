<?php

declare(strict_types=1);

namespace App\Service\Telegram;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Project;
use App\Service\Issue\IssueLevel;
use App\Service\Webhook\WebhookNotifier;
use Psr\Log\LoggerInterface;

/**
 * Sends alerts according to the project's alert settings: new issue,
 * regression, minimum level, optional volume threshold and chat override.
 * Telegram and generic webhook delivery are independent.
 */
final class IssueAlerter
{
    public function __construct(
        private readonly TelegramChannel $telegram,
        private readonly LoggerInterface $logger,
        private readonly ?WebhookNotifier $webhooks = null,
    ) {
    }

    public function onNewIssue(Project $project, Issue $issue, Event $event): void
    {
        if ($issue->isMuted() || !$project->isAlertOnNew()) {
            return;
        }
        if ($event->getLevel() < $project->getAlertMinLevel()) {
            return;
        }

        $this->send('issue.new', $project, $issue, $event, $this->buildMessage($project, $issue, $event, '1st occurrence'));
    }

    public function onReopenedIssue(Project $project, Issue $issue, Event $event): void
    {
        if ($issue->isMuted() || !$project->isAlertOnRegression()) {
            return;
        }
        if ($event->getLevel() < $project->getAlertMinLevel()) {
            return;
        }

        $this->send('issue.regression', $project, $issue, $event, $this->buildMessage($project, $issue, $event, 'reopened'));
    }

    public function onThreshold(Project $project, Issue $issue, Event $event): void
    {
        if ($issue->isMuted()) {
            return;
        }
        $threshold = $project->getAlertThresholdCount();
        if ($threshold === null || $issue->getCount() < $threshold) {
            return;
        }
        if ($event->getLevel() < $project->getAlertMinLevel()) {
            return;
        }

        $this->send(
            'issue.threshold',
            $project,
            $issue,
            $event,
            $this->buildMessage($project, $issue, $event, sprintf('%d events', $threshold)),
        );
    }

    private function send(string $eventName, Project $project, Issue $issue, Event $event, string $text): void
    {
        if ($project->isTelegramEnabled()) {
            try {
                $result = $this->telegram->notify($text, $project->getTelegramChatId());
                if ($result['sent']) {
                    $this->logger->info('IssueAlerter: Telegram sent', [
                        'event' => $eventName,
                        'project_id' => $project->getId(),
                        'issue_id' => $issue->getId(),
                    ]);
                } else {
                    $this->logger->warning('IssueAlerter: Telegram not sent', [
                        'event' => $eventName,
                        'detail' => $result['detail'],
                        'project_id' => $project->getId(),
                        'issue_id' => $issue->getId(),
                    ]);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('IssueAlerter: notify failed', [
                    'project_id' => $project->getId(),
                    'issue_id' => $issue->getId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->webhooks?->sendIssue($eventName, $project, $issue, $event);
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
