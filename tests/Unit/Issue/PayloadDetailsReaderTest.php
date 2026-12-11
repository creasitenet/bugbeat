<?php

declare(strict_types=1);

namespace App\Tests\Unit\Issue;

use App\Service\Issue\PayloadDetailsReader;
use PHPUnit\Framework\TestCase;

final class PayloadDetailsReaderTest extends TestCase
{
    public function testReadsBreadcrumbsRequestAndUser(): void
    {
        $payload = json_encode([
            'breadcrumbs' => ['values' => [[
                'timestamp' => 1_794_396_448.584,
                'category' => 'http',
                'level' => 'info',
                'message' => 'POST /checkout',
                'data' => ['status_code' => 200],
            ]]],
            'request' => [
                'method' => 'POST',
                'url' => 'https://shop.example/checkout',
                'query_string' => 'step=pay',
                'headers' => [
                    'User-Agent' => 'SmokeBot/2',
                    ['X-Request-Id', 'abc123'],
                ],
                'data' => ['order_id' => 42],
            ],
            'user' => [
                'id' => 'usr_42',
                'email' => 'buyer@example.com',
                'ip_address' => '192.0.2.44',
            ],
        ], JSON_THROW_ON_ERROR);

        $details = (new PayloadDetailsReader())->read($payload);

        self::assertCount(1, $details['breadcrumbs']);
        self::assertSame('http', $details['breadcrumbs'][0]['category']);
        self::assertSame('POST /checkout', $details['breadcrumbs'][0]['message']);
        self::assertSame('2026-11-11T11:27:28+00:00', $details['breadcrumbs'][0]['timestamp']);

        self::assertSame('POST', $details['request']['method']);
        self::assertSame('https://shop.example/checkout', $details['request']['url']);
        self::assertSame('step=pay', $details['request']['query_string']);
        self::assertSame('SmokeBot/2', $details['request']['headers']['User-Agent']);
        self::assertSame('abc123', $details['request']['headers']['X-Request-Id']);
        self::assertStringContainsString('"order_id": 42', (string) $details['request']['body']);

        self::assertSame('usr_42', $details['user']['id']);
        self::assertSame('buyer@example.com', $details['user']['email']);
        self::assertSame('192.0.2.44', $details['user']['ip_address']);
    }

    public function testAcceptsBrowserBreadcrumbList(): void
    {
        $payload = json_encode([
            'breadcrumbs' => [[
                'timestamp' => 1_794_397_163.129,
                'category' => 'ui.click',
                'message' => 'button#pay',
            ]],
        ], JSON_THROW_ON_ERROR);

        $details = (new PayloadDetailsReader())->read($payload);

        self::assertCount(1, $details['breadcrumbs']);
        self::assertSame('ui.click', $details['breadcrumbs'][0]['category']);
    }
}
