<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;

final readonly class NormalisedEnrolment
{
    public function __construct(
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public string $status,
        public DateTimeImmutable $sourceUpdatedAt,
        public ?string $notes,
    ) {
    }

    public function identityKey(): string
    {
        return $this->email . "\0" . $this->courseCode;
    }

    public function duplicateKey(): string
    {
        return $this->email . "\0" . $this->courseCode . "\0" . $this->role;
    }
}
