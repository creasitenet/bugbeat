<?php

declare(strict_types=1);

namespace App\Tests\Unit\Telegram;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Project;
use App\Service\Telegram\IssueAlerter;
use App\Service\Telegram\TelegramChannel;
use App\Service\Webhook\WebhookNotifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class IssueAlerterTest extends TestCase
{
    public function testNotifiesOnErrorLevelNewIssue(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::once())
            ->method('notify')
            ->with(
                self::logicalAnd(
                    self::stringContains('[errors] error in My Project'),
                    self::stringContains('RuntimeException: boom'),
                ),
                null,
            )
            ->willReturn(['ok' => true, 'sent' => true, 'detail' => 'ok']);

        $alerter = new IssueAlerter($telegram, new NullLogger());
        $alerter->onNewIssue($this->project(), $this->issue(), $this->event(8));
    }

    public function testEscapesUserDataInMarkdownMessage(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::once())
            ->method('notify')
            ->with(self::stringContains('*what\_now\**'), null)
            ->willReturn(['ok' => true, 'sent' => true, 'detail' => 'ok']);

        $issue = (new Issue())
            ->setTitle('what_now*')
            ->setCulprit('Foo.php::run')
            ->setLevel(8);

        $alerter = new IssueAlerter($telegram, new NullLogger());
        $alerter->onNewIssue($this->project(), $issue, $this->event(8));
    }

    public function testSkipsIssuesBelowProjectMinimumLevel(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $alerter = new IssueAlerter($telegram, new NullLogger());
        $alerter->onNewIssue($this->project(), $this->issue(), $this->event(6));
    }

    public function testSkipsWhenTelegramIsDisabledForProject(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $project = $this->project()->setTelegramEnabled(false);
        $alerter = new IssueAlerter($telegram, new NullLogger());
        $alerter->onNewIssue($project, $this->issue(), $this->event(8));
    }

    public function testSkipsNewIssueWhenDisabled(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $project = $this->project()->setAlertOnNew(false);
        $alerter = new IssueAlerter($telegram, new NullLogger());
        $alerter->onNewIssue($project, $this->issue(), $this->event(8));
    }

    public function testSwallowsNotifyFailuresAndLogsWarning(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::once())
            ->method('notify')
            ->willThrowException(new \RuntimeException('network down'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(self::stringContains('IssueAlerter'), self::arrayHasKey('error'));

        $alerter = new IssueAlerter($telegram, $logger);
        $alerter->onNewIssue($this->project(), $this->issue(), $this->event(10));
    }

    public function testDoesNotRenotifyReopenedByDefault(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $alerter = new IssueAlerter($telegram, new NullLogger());
        $alerter->onReopenedIssue($this->project(), $this->issue(), $this->event(8));
    }

    public function testRenotifiesReopenedWhenEnabled(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::once())
            ->method('notify')
            ->with(
                self::logicalAnd(
                    self::stringContains('[errors] error in My Project'),
                    self::stringContains('reopened'),
                ),
                null,
            )
            ->willReturn(['ok' => true, 'sent' => true, 'detail' => 'ok']);

        $project = $this->project()->setAlertOnRegression(true);
        $alerter = new IssueAlerter($telegram, new NullLogger());
        $alerter->onReopenedIssue($project, $this->issue(), $this->event(8));
    }

    public function testThresholdAlertsAtConfiguredCount(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::once())
            ->method('notify')
            ->with(self::stringContains('5 events'), null)
            ->willReturn(['ok' => true, 'sent' => true, 'detail' => 'ok']);

        $project = $this->project()->setAlertThresholdCount(5);
        $issue = $this->issue()->setCount(5);
        $alerter = new IssueAlerter($telegram, new NullLogger());
        $alerter->onThreshold($project, $issue, $this->event(8));
    }

    public function testThresholdSkipsBelowCount(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $project = $this->project()->setAlertThresholdCount(5);
        $issue = $this->issue()->setCount(4);
        $alerter = new IssueAlerter($telegram, new NullLogger());
        $alerter->onThreshold($project, $issue, $this->event(8));
    }

    public function testMutedIssueDoesNotRenotifyReopened(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $project = $this->project()->setAlertOnRegression(true);
        $issue = $this->issue()->muteUntil(new \DateTimeImmutable('+1 hour'));
        (new IssueAlerter($telegram, new NullLogger()))->onReopenedIssue($project, $issue, $this->event(8));
    }

    public function testMutedIssueDoesNotSendThresholdAlert(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $project = $this->project()->setAlertThresholdCount(5);
        $issue = $this->issue()->setCount(5)->muteUntil(new \DateTimeImmutable('+1 hour'));
        (new IssueAlerter($telegram, new NullLogger()))->onThreshold($project, $issue, $this->event(8));
    }

    public function testWebhookSendsEvenWhenTelegramIsDisabled(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $webhooks = $this->createMock(WebhookNotifier::class);
        $webhooks->expects(self::once())
            ->method('sendIssue')
            ->with('issue.new', self::anything(), self::anything(), self::anything());

        $project = $this->project()->setTelegramEnabled(false)->setWebhookEnabled(true);
        (new IssueAlerter($telegram, new NullLogger(), $webhooks))
            ->onNewIssue($project, $this->issue(), $this->event(8));
    }

    public function testUsesProjectChatOverride(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::once())
            ->method('notify')
            ->with(self::anything(), '12345')
            ->willReturn(['ok' => true, 'sent' => true, 'detail' => 'ok']);

        $project = $this->project()->setTelegramChatId('12345');
        $alerter = new IssueAlerter($telegram, new NullLogger());
        $alerter->onNewIssue($project, $this->issue(), $this->event(8));
    }

    private function project(): Project
    {
        return (new Project())->setName('My Project')->setSlug('my-project');
    }

    private function issue(): Issue
    {
        return (new Issue())
            ->setTitle('RuntimeException: boom')
            ->setCulprit('Foo.php::run')
            ->setLevel(8);
    }

    private function event(int $level): Event
    {
        return (new Event())->setLevel($level);
    }
}
