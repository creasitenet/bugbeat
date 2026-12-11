<?php

declare(strict_types=1);

namespace App\Tests\Unit\Issue;

use App\Service\Issue\IssueLevel;
use PHPUnit\Framework\TestCase;

final class IssueLevelTest extends TestCase
{
    public function testFromFilterMapsUiValuesToStoredSeverity(): void
    {
        self::assertSame(IssueLevel::FATAL, IssueLevel::fromFilter('fatal'));
        self::assertSame(IssueLevel::ERROR, IssueLevel::fromFilter('error'));
        self::assertSame(IssueLevel::WARNING, IssueLevel::fromFilter('warn'));
        self::assertSame(IssueLevel::INFO, IssueLevel::fromFilter('info'));
        self::assertSame(IssueLevel::DEBUG, IssueLevel::fromFilter('debug'));
        self::assertSame(IssueLevel::TRACE, IssueLevel::fromFilter('trace'));
        self::assertSame(IssueLevel::INFO, IssueLevel::fromFilter('log'));
        self::assertNull(IssueLevel::fromFilter(''));
        self::assertNull(IssueLevel::fromFilter(null));
    }

    public function testLabelMatchesFilterBuckets(): void
    {
        self::assertSame('fatal', IssueLevel::label(IssueLevel::FATAL));
        self::assertSame('error', IssueLevel::label(IssueLevel::ERROR));
        self::assertSame('warning', IssueLevel::label(IssueLevel::WARNING));
        self::assertSame('info', IssueLevel::label(IssueLevel::INFO));
        self::assertSame('debug', IssueLevel::label(IssueLevel::DEBUG));
        self::assertSame('trace', IssueLevel::label(IssueLevel::TRACE));
    }
}
