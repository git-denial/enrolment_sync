<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\AucklandTimeParser;
use PHPUnit\Framework\TestCase;

final class AucklandTimeParserTest extends TestCase
{
    public function testConvertsNzdtAndNzstToUtc(): void
    {
        $parser = new AucklandTimeParser();

        // 2026-03-11 is NZDT (UTC+13)
        $nzdt = $parser->parseToUtc('2026-03-11T09:00:00');
        self::assertNotNull($nzdt);
        self::assertSame('2026-03-10T20:00:00+00:00', $nzdt->format('c'));

        // 2026-05-01 is NZST (UTC+12)
        $nzst = $parser->parseToUtc('2026-05-01 09:00:00');
        self::assertNotNull($nzst);
        self::assertSame('2026-04-30T21:00:00+00:00', $nzst->format('c'));
    }

    public function testRejectsNonExistentDstSpringForwardTime(): void
    {
        $parser = new AucklandTimeParser();

        // NZ DST starts 2026-09-27 at 02:00 -> jumps to 03:00; 02:30 does not exist.
        self::assertNull($parser->parseToUtc('2026-09-27T02:30:00'));
    }

    public function testHandlesDstFallBackOverlapDeterministically(): void
    {
        $parser = new AucklandTimeParser();

        // NZ DST ends 2026-04-05 at 03:00 -> falls back to 02:00.
        $parsed = $parser->parseToUtc('2026-04-05T02:30:00');
        self::assertNotNull($parsed);
        self::assertSame('UTC', $parsed->getTimezone()->getName());
    }

    public function testRejectsImpossibleCalendarDate(): void
    {
        $parser = new AucklandTimeParser();

        self::assertNull($parser->parseToUtc('2026-02-30T09:00:00'));
        self::assertNull($parser->parseToUtc('not-a-date'));
    }
}
