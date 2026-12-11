<?php

declare(strict_types=1);

namespace App\Service\Webhook;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Monitor;
use App\Entity\Project;
use App\Service\Issue\IssueLevel;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Generic outbound webhook for issue and uptime transitions. The payload is
 * small and stable so external consumers can ingest it without
 * knowing Bugbeat's database schema.
 */
final class WebhookNotifier
{
    private const float TIMEOUT_SECONDS = 3.0;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
        private readonly string $publicUrl = '',
    ) {
    }

    public function sendIssue(string $event, Project $project, Issue $issue, Event $occurrence): void
    {
        if (!$project->isWebhookEnabled() || $project->getWebhookUrl() === null) {
            return;
        }

        $payload = [
            'event' => $event,
            'sent_at' => gmdate(\DATE_ATOM),
            'project' => [
                'id' => $project->getId(),
                'name' => $project->getName(),
                'slug' => $project->getSlug(),
            ],
            'issue' => [
                'id' => $issue->getId(),
                'title' => $issue->getTitle(),
                'level' => IssueLevel::label($issue->getLevel()),
                'count' => $issue->getCount(),
                'culprit' => $issue->getCulprit(),
                'status' => $issue->getStatus(),
                'url' => $this->issueUrl($issue),
            ],
            'occurrence' => [
                'id' => $occurrence->getId(),
                'environment' => $occurrence->getEnvironment(),
                'release' => $occurrence->getReleaseTag(),
                'received_at' => $occurrence->getReceivedAt()->format(\DateTimeInterface::ATOM),
            ],
        ];

        $this->send($project->getWebhookUrl(), $project->getWebhookSecret(), $payload);
    }

    public function sendMonitor(string $event, Monitor $monitor, ?string $error = null, ?int $downtimeSeconds = null): void
    {
        if (!$monitor->isWebhookEnabled() || $monitor->getWebhookUrl() === null) {
            return;
        }

        $payload = [
            'event' => $event,
            'sent_at' => gmdate(\DATE_ATOM),
            'monitor' => [
                'id' => $monitor->getId(),
                'name' => $monitor->getName(),
                'url' => $monitor->getUrl(),
                'status' => $monitor->getStatus(),
                'error' => $error,
                'downtime_seconds' => $downtimeSeconds,
                'dashboard_url' => $this->monitorUrl($monitor),
            ],
        ];

        $this->send($monitor->getWebhookUrl(), $monitor->getWebhookSecret(), $payload);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function send(string $url, ?string $secret, array $payload): void
    {
        $body = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        if ($body === false) {
            $this->logger->warning('Webhook: payload could not be encoded');

            return;
        }

        $headers = [
            'Content-Type' => 'application/json',
            'X-Bugbeat-Event' => (string) ($payload['event'] ?? 'event'),
        ];
        if ($secret !== null && $secret !== '') {
            $headers['X-Bugbeat-Signature'] = 'sha256='.hash_hmac('sha256', $body, $secret);
        }

        try {
            $response = $this->http->request('POST', $url, [
                'body' => $body,
                'headers' => $headers,
                'timeout' => self::TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                $this->logger->warning('Webhook rejected', [
                    'status' => $status,
                    'event' => $payload['event'] ?? null,
                ]);
            } else {
                $this->logger->info('Webhook sent', [
                    'status' => $status,
                    'event' => $payload['event'] ?? null,
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Webhook delivery failed', [
                'event' => $payload['event'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function issueUrl(Issue $issue): ?string
    {
        $base = rtrim(trim($this->publicUrl), '/');

        return $base === '' ? null : $base.'/issues/'.$issue->getId();
    }

    private function monitorUrl(Monitor $monitor): ?string
    {
        $base = rtrim(trim($this->publicUrl), '/');

        return $base === '' ? null : $base.'/dashboard/monitors/'.$monitor->getId();
    }
}
