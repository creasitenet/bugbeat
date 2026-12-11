<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Issue;
use PHPUnit\Framework\TestCase;

final class IssueMuteTest extends TestCase
{
    public function testMuteExpiresWithoutAJob(): void
    {
        $issue = new Issue();
        $now = new \DateTimeImmutable('2026-12-11 12:00:00', new \DateTimeZone('UTC'));

        self::assertFalse($issue->isMuted($now));

        $issue->muteUntil($now->modify('+1 hour'));
        self::assertTrue($issue->isMuted($now));
        self::assertFalse($issue->isMuted($now->modify('+1 hour')));
        self::assertFalse($issue->isMuted($now->modify('+2 hours')));

        $issue->unmute();
        self::assertNull($issue->getMutedUntil());
        self::assertFalse($issue->isMuted($now));
    }
}
