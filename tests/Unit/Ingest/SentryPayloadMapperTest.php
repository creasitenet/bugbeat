<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ingest;

use App\Service\Ingest\SentryPayloadMapper;
use App\Service\Issue\IssueLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SentryPayloadMapperTest extends TestCase
{
    #[DataProvider('levels')]
    public function testMapsEverySentryLevelToStoredSeverity(mixed $raw, int $expected): void
    {
        $mapped = SentryPayloadMapper::map(['level' => $raw]);

        self::assertSame($expected, $mapped['level']);
    }

    public function testFingerprintIgnoresLineNumbers(): void
    {
        $first = SentryPayloadMapper::map($this->exceptionPayload('RuntimeException', 'boom', 42));
        $second = SentryPayloadMapper::map($this->exceptionPayload('RuntimeException', 'boom', 99));

        self::assertSame($first['fingerprint'], $second['fingerprint']);
    }

    public function testFingerprintNormalizesVariableMessageParts(): void
    {
        $first = SentryPayloadMapper::map(['message' => 'Payment 123 failed for 192.0.2.10']);
        $second = SentryPayloadMapper::map(['message' => 'Payment 456 failed for 192.0.2.20']);

        self::assertSame($first['fingerprint'], $second['fingerprint']);
    }

    public function testFingerprintNormalizesHashedBundleNames(): void
    {
        $first = SentryPayloadMapper::map($this->browserPayload('https://cdn.example/app-12345678.js'));
        $second = SentryPayloadMapper::map($this->browserPayload('https://cdn.example/app-87654321.js'));

        self::assertSame($first['fingerprint'], $second['fingerprint']);
    }

    /**
     * @return array<string, mixed>
     */
    private function exceptionPayload(string $type, string $value, int $line): array
    {
        return [
            'exception' => ['values' => [[
                'type' => $type,
                'value' => $value,
                'stacktrace' => ['frames' => [[
                    'filename' => 'src/Checkout.php',
                    'function' => 'pay',
                    'lineno' => $line,
                    'in_app' => true,
                ]]],
            ]]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function browserPayload(string $filename): array
    {
        return [
            'platform' => 'javascript',
            'exception' => ['values' => [[
                'type' => 'TypeError',
                'value' => 'cannot read property',
                'stacktrace' => ['frames' => [[
                    'filename' => $filename,
                    'function' => 'payWithCard',
                    'lineno' => 64,
                    'in_app' => true,
                ]]],
            ]]],
        ];
    }

    /**
     * @return iterable<string, array{0: mixed, 1: int}>
     */
    public static function levels(): iterable
    {
        yield 'absent defaults to error' => [null, IssueLevel::ERROR];
        yield 'fatal' => ['fatal', IssueLevel::FATAL];
        yield 'critical alias' => ['critical', IssueLevel::FATAL];
        yield 'error' => ['error', IssueLevel::ERROR];
        yield 'warning' => ['warning', IssueLevel::WARNING];
        yield 'warn alias' => ['warn', IssueLevel::WARNING];
        yield 'log maps to info' => ['log', IssueLevel::INFO];
        yield 'info' => ['info', IssueLevel::INFO];
        yield 'debug' => ['debug', IssueLevel::DEBUG];
        yield 'trace' => ['trace', IssueLevel::TRACE];
        yield 'numeric' => [6, IssueLevel::WARNING];
    }
}
