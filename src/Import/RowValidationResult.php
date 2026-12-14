<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class RowValidationResult
{
    /**
     * @param list<string> $errors
     */
    private function __construct(
        public bool $valid,
        public ?NormalisedEnrolment $enrolment,
        public ?ReasonCode $reason,
        public array $errors,
    ) {
    }

    public static function valid(NormalisedEnrolment $enrolment): self
    {
        return new self(true, $enrolment, null, []);
    }

    /**
     * @param list<string> $errors
     */
    public static function invalid(ReasonCode $reason, array $errors): self
    {
        return new self(false, null, $reason, $errors);
    }
}
