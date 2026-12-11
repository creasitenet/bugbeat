<?php

declare(strict_types=1);

namespace App\Tests\Unit\Issue;

use App\Service\Issue\StacktraceReader;
use PHPUnit\Framework\TestCase;

final class StacktraceReaderTest extends TestCase
{
    public function testReadsExceptionChainAndEnrichesLatestFrames(): void
    {
        $payload = json_encode([
            'exception' => ['values' => [
                [
                    'type' => 'RootCause',
                    'value' => 'database down',
                    'stacktrace' => ['frames' => [
                        ['filename' => 'src/Db.php', 'function' => 'connect', 'lineno' => 10, 'in_app' => true],
                    ]],
                ],
                [
                    'type' => 'TopLevel',
                    'value' => 'checkout failed',
                    'mechanism' => ['type' => 'generic', 'handled' => false],
                    'stacktrace' => ['frames' => [
                        [
                            'filename' => 'src/Checkout.php',
                            'function' => 'pay',
                            'lineno' => 42,
                            'in_app' => true,
                            'pre_context' => ['$amount = 10;', '$card = $request->card;'],
                            'context_line' => 'throw new CheckoutException();',
                            'post_context' => ['return $result;'],
                            'vars' => ['amount' => 10, 'paid' => false, 'payload' => ['id' => 7]],
                        ],
                    ]],
                ],
            ]],
        ], JSON_THROW_ON_ERROR);

        $reader = new StacktraceReader();

        $first = $reader->frames($payload);
        self::assertSame('src/Db.php', $first[0]['filename']);

        $latest = $reader->latestFrames($payload);
        self::assertCount(1, $latest);
        self::assertSame('src/Checkout.php', $latest[0]['filename']);
        self::assertSame('10', $latest[0]['vars']['amount']);
        self::assertSame('false', $latest[0]['vars']['paid']);
        self::assertStringContainsString('"id":7', $latest[0]['vars']['payload']);
        self::assertSame(42, $latest[0]['context'][2]['number']);
        self::assertSame('throw new CheckoutException();', $latest[0]['context'][2]['text']);
        self::assertTrue($latest[0]['context'][2]['current']);
        self::assertSame(43, $latest[0]['context'][3]['number']);

        $exceptions = $reader->exceptions($payload);
        self::assertCount(2, $exceptions);
        self::assertSame('RootCause', $exceptions[0]['type']);
        self::assertSame('TopLevel', $exceptions[1]['type']);
        self::assertFalse($exceptions[1]['handled']);
        self::assertSame('generic', $exceptions[1]['mechanism']);
        self::assertSame('src/Checkout.php', $exceptions[1]['stacktrace'][0]['filename']);
    }
}
