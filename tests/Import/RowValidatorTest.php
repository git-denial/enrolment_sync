<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\AucklandTimeParser;
use EnrolmentSync\Import\FieldNormaliser;
use EnrolmentSync\Import\ReasonCode;
use EnrolmentSync\Import\RowValidator;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    private RowValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new RowValidator(
            new FieldNormaliser(),
            new AucklandTimeParser(),
        );
    }

    public function testValidatesAndNormalisesValidRow(): void
    {
        $result = $this->validator->validate([
            'email' => '  Sofia.Obrien@EXAMPLE.COM ',
            'first_name' => ' sofia ',
            'last_name' => "o'brien",
            'course_code' => 'eng120',
            'role' => ' Student ',
            'starts_at' => '2026-03-24T09:00:00',
            'ends_at' => '2026-11-24T17:00:00',
            'status' => 'ACTIVE',
            'source_updated_at' => '2026-02-24T08:00:00',
            'notes' => '  Campus B  ',
        ]);

        self::assertTrue($result->valid);
        self::assertNotNull($result->enrolment);
        self::assertSame('sofia.obrien@example.com', $result->enrolment->email);
        self::assertSame('Sofia', $result->enrolment->firstName);
        self::assertSame("O'Brien", $result->enrolment->lastName);
        self::assertSame('ENG120', $result->enrolment->courseCode);
        self::assertSame('student', $result->enrolment->role);
        self::assertSame('active', $result->enrolment->status);
        self::assertSame('Campus B', $result->enrolment->notes);
    }

    public function testRejectsMissingField(): void
    {
        $result = $this->validator->validate([
            'email' => 'user10@example.com',
            'first_name' => 'Omar',
            'last_name' => '',
            'course_code' => 'BIO150',
            'role' => 'teacher',
            'starts_at' => '2026-03-16T09:00:00',
            'ends_at' => '2026-11-16T17:00:00',
            'status' => 'suspended',
            'source_updated_at' => '2026-02-16T08:00:00',
        ]);

        self::assertFalse($result->valid);
        self::assertSame(ReasonCode::MissingField, $result->reason);
    }

    public function testRejectsInvalidEmail(): void
    {
        $result = $this->validator->validate([
            'email' => 'john@example.com@example.com',
            'first_name' => 'Mei',
            'last_name' => 'Doe',
            'course_code' => 'MATH200',
            'role' => 'assistant',
            'starts_at' => '2026-03-27T09:00:00',
            'ends_at' => '2026-11-27T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-27T08:00:00',
        ]);

        self::assertFalse($result->valid);
        self::assertSame(ReasonCode::InvalidEmail, $result->reason);
    }

    public function testRejectsBadDate(): void
    {
        $result = $this->validator->validate([
            'email' => 'user1@example.com',
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => 'student',
            'starts_at' => '2026-09-27T02:30:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ]);

        self::assertFalse($result->valid);
        self::assertSame(ReasonCode::BadDate, $result->reason);
    }

    public function testRejectsEndsEqualToStart(): void
    {
        $result = $this->validator->validate([
            'email' => 'user1@example.com',
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-03-11T09:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ]);

        self::assertFalse($result->valid);
        self::assertSame(ReasonCode::EndsBeforeStart, $result->reason);
    }

    public function testRejectsEndsBeforeStart(): void
    {
        $result = $this->validator->validate([
            'email' => 'user1@example.com',
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => 'student',
            'starts_at' => '2026-11-11T17:00:00',
            'ends_at' => '2026-03-11T09:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ]);

        self::assertFalse($result->valid);
        self::assertSame(ReasonCode::EndsBeforeStart, $result->reason);
    }
}
