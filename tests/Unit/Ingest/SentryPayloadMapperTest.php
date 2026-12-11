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
