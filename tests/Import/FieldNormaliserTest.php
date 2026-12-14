<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\FieldNormaliser;
use PHPUnit\Framework\TestCase;

final class FieldNormaliserTest extends TestCase
{
    public function testNormalisesEmailNamesAndCourseCode(): void
    {
        $normaliser = new FieldNormaliser();

        self::assertSame('user15@example.com', $normaliser->normaliseEmail('  USER15@EXAMPLE.COM  '));
        self::assertSame("O'Brien", $normaliser->normaliseName("  o'BRIEN "));
        self::assertSame('Jean-Luc', $normaliser->normaliseName('  jean-luc  '));
        self::assertSame('Jane Marie', $normaliser->normaliseName("  JANE   marie\t"));
        self::assertSame('CS101', $normaliser->normaliseCourseCode('  cs 101 '));
        self::assertNull($normaliser->normaliseNotes('   '));
        self::assertSame('Transferred', $normaliser->normaliseNotes('  Transferred  '));
    }
}
