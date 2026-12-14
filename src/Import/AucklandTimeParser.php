<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use DateTimeZone;

final class AucklandTimeParser
{
    private const array SUPPORTED_FORMATS = [
        'Y-m-d\TH:i:s',
        'Y-m-d H:i:s',
        'Y-m-d\TH:i',
        'Y-m-d H:i',
        'Y/m/d H:i:s',
        'Y/m/d\TH:i:s',
    ];

    private DateTimeZone $aucklandTz;
    private DateTimeZone $utcTz;

    public function __construct()
    {
        $this->aucklandTz = new DateTimeZone('Pacific/Auckland');
        $this->utcTz = new DateTimeZone('UTC');
    }

    public function parseToUtc(string $raw): ?DateTimeImmutable
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        foreach (self::SUPPORTED_FORMATS as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!' . $format, $trimmed, $this->aucklandTz);
            if ($parsed === false) {
                continue;
            }

            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                continue;
            }

            // Round-trip check rejects non-existent local times during DST spring-forward gaps.
            if ($parsed->format($format) !== $trimmed) {
                return null;
            }

            return $parsed->setTimezone($this->utcTz);
        }

        return null;
    }
}
