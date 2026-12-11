<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Monitor;
use App\Entity\Project;
use App\Message\Notification\NotifyMonitorDownMessage;
use App\Message\Notification\NotifyNewIssueMessage;
use App\MessageHandler\Notification\IssueNotificationHandler;
use App\MessageHandler\Notification\MonitorNotificationHandler;
use App\Repository\EventRepository;
use App\Repository\IssueRepository;
use App\Repository\MonitorRepository;
use App\Repository\ProjectRepository;
use App\Service\Telegram\IssueAlerter;
use App\Service\Telegram\MonitorAlerter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class NotificationHandlersTest extends TestCase
{
    public function testIssueHandlerDispatchesNewIssueToAlerter(): void
    {
        $project = new Project();
        $issue = new Issue();
        $event = new Event();

        $projects = $this->createMock(ProjectRepository::class);
        $projects->expects(self::once())->method('find')->with($project->getId())->willReturn($project);
        $issues = $this->createMock(IssueRepository::class);
        $issues->expects(self::once())->method('find')->with($issue->getId())->willReturn($issue);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('find')->with('42')->willReturn($event);

        $alerter = $this->createMock(IssueAlerter::class);
        $alerter->expects(self::once())->method('onNewIssue')->with($project, $issue, $event);

        $handler = new IssueNotificationHandler($projects, $issues, $events, $alerter);
        $handler(new NotifyNewIssueMessage($project->getId(), $issue->getId(), '42'));
    }

    public function testIssueHandlerIgnoresMissingContext(): void
    {
        $projects = $this->createStub(ProjectRepository::class);
        $projects->method('find')->willReturn(null);
        $issues = $this->createStub(IssueRepository::class);
        $issues->method('find')->willReturn(null);
        $events = $this->createStub(EventRepository::class);
        $events->method('find')->willReturn(null);

        $alerter = $this->createMock(IssueAlerter::class);
        $alerter->expects(self::never())->method('onNewIssue');

        $handler = new IssueNotificationHandler($projects, $issues, $events, $alerter);
        $handler(new NotifyNewIssueMessage(Uuid::v4()->toRfc4122(), Uuid::v4()->toRfc4122(), '42'));
    }

    public function testMonitorHandlerDispatchesDownToAlerter(): void
    {
        $monitor = Monitor::create(Uuid::v4()->toRfc4122(), 'https://example.com/health', 'api-prod');

        $monitors = $this->createMock(MonitorRepository::class);
        $monitors->expects(self::once())->method('find')->with($monitor->getId())->willReturn($monitor);

        $alerter = $this->createMock(MonitorAlerter::class);
        $alerter->expects(self::once())->method('onDown')->with($monitor, 'HTTP 500');

        $handler = new MonitorNotificationHandler($monitors, $alerter);
        $handler(new NotifyMonitorDownMessage($monitor->getId(), 'HTTP 500'));
    }

    public function testMonitorHandlerIgnoresMissingMonitor(): void
    {
        $monitors = $this->createStub(MonitorRepository::class);
        $monitors->method('find')->willReturn(null);

        $alerter = $this->createMock(MonitorAlerter::class);
        $alerter->expects(self::never())->method('onDown');

        $handler = new MonitorNotificationHandler($monitors, $alerter);
        $handler(new NotifyMonitorDownMessage(Uuid::v4()->toRfc4122(), null));
    }
}
