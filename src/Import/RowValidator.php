<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class RowValidator
{
    private const array REQUIRED_FIELDS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    private const array VALID_ROLES = ['student', 'teacher', 'assistant'];
    private const array VALID_STATUSES = ['active', 'suspended'];

    public function __construct(
        private readonly FieldNormaliser $normaliser,
        private readonly AucklandTimeParser $timeParser,
    ) {
    }

    /**
     * @param array<string, string> $row
     */
    public function validate(array $row): RowValidationResult
    {
        $errors = [];
        $primaryReason = null;

        $recordFailure = static function (ReasonCode $reason, string $message) use (&$errors, &$primaryReason): void {
            if ($primaryReason === null) {
                $primaryReason = $reason;
            }
            $errors[] = $message;
        };

        $trimmed = [];
        foreach (self::REQUIRED_FIELDS as $field) {
            $value = trim($row[$field] ?? '');
            $trimmed[$field] = $value;
            if ($value === '') {
                $recordFailure(ReasonCode::MissingField, sprintf('Missing required field: %s', $field));
            }
        }

        $firstName = $this->normaliser->normaliseName($trimmed['first_name']);
        if (mb_strlen($firstName, 'UTF-8') > 255) {
            $recordFailure(
                ReasonCode::FieldTooLong,
                'first_name exceeds maximum length of 255 characters',
            );
        }

        $lastName = $this->normaliser->normaliseName($trimmed['last_name']);
        if (mb_strlen($lastName, 'UTF-8') > 255) {
            $recordFailure(
                ReasonCode::FieldTooLong,
                'last_name exceeds maximum length of 255 characters',
            );
        }

        $courseCode = $this->normaliser->normaliseCourseCode($trimmed['course_code']);
        if (mb_strlen($courseCode, 'UTF-8') > 64) {
            $recordFailure(
                ReasonCode::FieldTooLong,
                'course_code exceeds maximum length of 64 characters',
            );
        }

        $email = $this->normaliser->normaliseEmail($trimmed['email']);
        if ($email !== '' && (strlen($email) > 320 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $recordFailure(ReasonCode::InvalidEmail, sprintf('Invalid email address: %s', $trimmed['email']));
        }

        $role = $this->normaliser->normaliseEnum($trimmed['role']);
        if ($role !== '' && !in_array($role, self::VALID_ROLES, true)) {
            $recordFailure(ReasonCode::MissingField, sprintf('Invalid role: %s', $trimmed['role']));
        }

        $status = $this->normaliser->normaliseEnum($trimmed['status']);
        if ($status !== '' && !in_array($status, self::VALID_STATUSES, true)) {
            $recordFailure(ReasonCode::MissingField, sprintf('Invalid status: %s', $trimmed['status']));
        }

        $startsAt = null;
        if ($trimmed['starts_at'] !== '') {
            $startsAt = $this->timeParser->parseToUtc($trimmed['starts_at']);
            if ($startsAt === null) {
                $recordFailure(ReasonCode::BadDate, sprintf('Invalid starts_at timestamp: %s', $trimmed['starts_at']));
            }
        }

        $endsAt = null;
        if ($trimmed['ends_at'] !== '') {
            $endsAt = $this->timeParser->parseToUtc($trimmed['ends_at']);
            if ($endsAt === null) {
                $recordFailure(ReasonCode::BadDate, sprintf('Invalid ends_at timestamp: %s', $trimmed['ends_at']));
            }
        }

        $sourceUpdatedAt = null;
        if ($trimmed['source_updated_at'] !== '') {
            $sourceUpdatedAt = $this->timeParser->parseToUtc($trimmed['source_updated_at']);
            if ($sourceUpdatedAt === null) {
                $recordFailure(
                    ReasonCode::BadDate,
                    sprintf('Invalid source_updated_at timestamp: %s', $trimmed['source_updated_at']),
                );
            }
        }

        if ($startsAt !== null && $endsAt !== null && $endsAt <= $startsAt) {
            $recordFailure(
                ReasonCode::EndsBeforeStart,
                sprintf('ends_at (%s) must be after starts_at (%s)', $trimmed['ends_at'], $trimmed['starts_at']),
            );
        }

        if ($primaryReason !== null || $startsAt === null || $endsAt === null || $sourceUpdatedAt === null) {
            return RowValidationResult::invalid($primaryReason ?? ReasonCode::MissingField, $errors);
        }

        return RowValidationResult::valid(new NormalisedEnrolment(
            email: $email,
            firstName: $this->normaliser->normaliseName($trimmed['first_name']),
            lastName: $this->normaliser->normaliseName($trimmed['last_name']),
            courseCode: $this->normaliser->normaliseCourseCode($trimmed['course_code']),
            role: $role,
            startsAt: $startsAt,
            endsAt: $endsAt,
            status: $status,
            sourceUpdatedAt: $sourceUpdatedAt,
            notes: $this->normaliser->normaliseNotes($row['notes'] ?? null),
        ));
    }
}
