<?php

declare(strict_types=1);

namespace App\Tests\Unit\Webhook;

use App\Entity\Event;
use App\Entity\Issue;
use App\Entity\Project;
use App\Service\Webhook\WebhookNotifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WebhookNotifierTest extends TestCase
{
    public function testSendsSignedIssuePayload(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('', ['http_code' => 202]);
        });

        $notifier = new WebhookNotifier($client, new NullLogger(), 'https://bugbeat.example');
        $project = (new Project())
            ->setName('Shop')
            ->setSlug('shop')
            ->setWebhookEnabled(true)
            ->setWebhookUrl('https://hooks.example.com/bugbeat')
            ->setWebhookSecret('secret');
        $issue = (new Issue())
            ->setTitle('RuntimeException: boom')
            ->setLevel(8)
            ->setCount(3)
            ->setCulprit('Foo.php::run');
        $event = (new Event())->setEnvironment('production')->setReleaseTag('1.2.3');

        $notifier->sendIssue('issue.new', $project, $issue, $event);

        self::assertSame('POST', $captured['method']);
        self::assertSame('https://hooks.example.com/bugbeat', $captured['url']);

        $body = (string) $captured['options']['body'];
        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('issue.new', $payload['event']);
        self::assertSame('Shop', $payload['project']['name']);
        self::assertSame('RuntimeException: boom', $payload['issue']['title']);
        self::assertSame('error', $payload['issue']['level']);
        self::assertSame('production', $payload['occurrence']['environment']);
        self::assertSame('https://bugbeat.example/issues/'.$issue->getId(), $payload['issue']['url']);

        $signature = $this->header($captured['options']['headers'] ?? [], 'X-Bugbeat-Signature');
        self::assertSame('sha256='.hash_hmac('sha256', $body, 'secret'), $signature);
    }

    public function testSkipsDisabledDestination(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(''));
        $notifier = new WebhookNotifier($client, new NullLogger());

        $project = (new Project())->setName('Shop')->setSlug('shop')->setWebhookUrl('https://hooks.example.com/bugbeat');
        $issue = (new Issue())->setTitle('boom')->setLevel(8);
        $event = new Event();

        $notifier->sendIssue('issue.new', $project, $issue, $event);

        self::assertSame(0, $client->getRequestsCount());
    }

    /**
     * @param array<array-key, mixed> $headers
     */
    private function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (\is_string($key) && strcasecmp($key, $name) === 0 && \is_string($value)) {
                return $value;
            }
            if (\is_string($value) && str_starts_with($value, $name.':')) {
                return trim(substr($value, \strlen($name) + 1));
            }
        }

        return null;
    }
}
