<?php

declare(strict_types=1);

namespace App\Tests\Unit\Telegram;

use App\Entity\Monitor;
use App\Service\Telegram\MonitorAlerter;
use App\Service\Telegram\TelegramChannel;
use App\Service\Webhook\WebhookNotifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

final class MonitorAlerterTest extends TestCase
{
    public function testSendsDownAndRecoveryAlertsByDefault(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::exactly(2))
            ->method('notify')
            ->with(self::anything(), null)
            ->willReturn(['ok' => true, 'sent' => true, 'detail' => 'ok']);

        $alerter = new MonitorAlerter($telegram, new NullLogger());
        $monitor = $this->monitor();

        $alerter->onDown($monitor, 'HTTP 500');
        $alerter->onRecovered($monitor, 125);
    }

    public function testSkipsDownAlertWhenDisabled(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $monitor = $this->monitor()->setAlertOnDown(false);
        (new MonitorAlerter($telegram, new NullLogger()))->onDown($monitor, 'HTTP 500');
    }

    public function testSkipsRecoveryAlertWhenDisabled(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $monitor = $this->monitor()->setAlertOnRecovered(false);
        (new MonitorAlerter($telegram, new NullLogger()))->onRecovered($monitor, 125);
    }

    public function testSkipsAllAlertsWhenTelegramIsDisabled(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $monitor = $this->monitor()->setTelegramEnabled(false);
        $alerter = new MonitorAlerter($telegram, new NullLogger());

        $alerter->onDown($monitor, 'HTTP 500');
        $alerter->onRecovered($monitor, 125);
    }

    public function testUsesMonitorChatOverride(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::once())
            ->method('notify')
            ->with(self::anything(), '-1001234567890')
            ->willReturn(['ok' => true, 'sent' => true, 'detail' => 'ok']);

        $monitor = $this->monitor()->setTelegramChatId('-1001234567890');
        (new MonitorAlerter($telegram, new NullLogger()))->onDown($monitor, 'HTTP 500');
    }

    public function testWebhookSendsEvenWhenTelegramIsDisabled(): void
    {
        $telegram = $this->createMock(TelegramChannel::class);
        $telegram->expects(self::never())->method('notify');

        $webhooks = $this->createMock(WebhookNotifier::class);
        $webhooks->expects(self::once())
            ->method('sendMonitor')
            ->with('monitor.down', self::anything(), 'HTTP 500', null);

        $monitor = $this->monitor()->setTelegramEnabled(false)->setWebhookEnabled(true);
        (new MonitorAlerter($telegram, new NullLogger(), $webhooks))->onDown($monitor, 'HTTP 500');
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
            ->with(self::stringContains('MonitorAlerter'), self::arrayHasKey('error'));

        (new MonitorAlerter($telegram, $logger))->onDown($this->monitor(), 'HTTP 500');
    }

    private function monitor(): Monitor
    {
        return Monitor::create(Uuid::v4()->toRfc4122(), 'https://example.com/health', 'api-prod');
    }
}
