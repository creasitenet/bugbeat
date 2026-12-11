<?php

declare(strict_types=1);

namespace App\Service\Telegram;

use App\Entity\Monitor;
use App\Service\Monitor\MonitorService;
use App\Service\Webhook\WebhookNotifier;
use Psr\Log\LoggerInterface;

/**
 * Sends uptime alerts on status transitions only ([uptime] prefix). Telegram
 * and generic webhook delivery are independent.
 */
final class MonitorAlerter
{
    public function __construct(
        private readonly TelegramChannel $telegram,
        private readonly LoggerInterface $logger,
        private readonly ?WebhookNotifier $webhooks = null,
    ) {
    }

    public function onDown(Monitor $monitor, ?string $error): void
    {
        if (!$monitor->isAlertOnDown()) {
            return;
        }

        $this->notify(\sprintf(
            "[uptime] DOWN — %s\n%s\n_%s_",
            TelegramChannel::escape($monitor->getName()),
            TelegramChannel::escape($monitor->getUrl()),
            TelegramChannel::escape($error ?? 'probe failed'),
        ), $monitor, 'down', 'monitor.down', $error, null);
    }

    public function onRecovered(Monitor $monitor, ?int $downtimeSeconds): void
    {
        if (!$monitor->isAlertOnRecovered()) {
            return;
        }

        $this->notify(\sprintf(
            "[uptime] RECOVERED — %s\n%s\n_Downtime: %s_",
            TelegramChannel::escape($monitor->getName()),
            TelegramChannel::escape($monitor->getUrl()),
            $downtimeSeconds === null ? 'unknown' : MonitorService::formatDuration($downtimeSeconds),
        ), $monitor, 'recovered', 'monitor.recovered', null, $downtimeSeconds);
    }

    private function notify(
        string $text,
        Monitor $monitor,
        string $kind,
        string $eventName,
        ?string $error,
        ?int $downtimeSeconds,
    ): void {
        if ($monitor->isTelegramEnabled()) {
            try {
                $result = $this->telegram->notify($text, $monitor->getTelegramChatId());
                if ($result['sent']) {
                    $this->logger->info('MonitorAlerter: Telegram sent', [
                        'event' => $eventName,
                        'monitor_id' => $monitor->getId(),
                    ]);
                } else {
                    $this->logger->warning('MonitorAlerter: Telegram not sent', [
                        'event' => $eventName,
                        'detail' => $result['detail'],
                        'monitor_id' => $monitor->getId(),
                    ]);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('MonitorAlerter: notify failed', [
                    'monitor_id' => $monitor->getId(),
                    'kind' => $kind,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->webhooks?->sendMonitor($eventName, $monitor, $error, $downtimeSeconds);
    }
}
