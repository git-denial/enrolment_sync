<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class FieldNormaliser
{
    public function normaliseEmail(string $raw): string
    {
        return mb_strtolower(trim($raw), 'UTF-8');
    }

    public function normaliseName(string $raw): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($raw));
        if ($collapsed === null || $collapsed === '') {
            return '';
        }

        $result = preg_replace_callback(
            '/(^|[\s\-\'])([^\s\-\']+)/u',
            static function (array $matches): string {
                $prefix = $matches[1];
                $word = mb_strtolower($matches[2], 'UTF-8');
                $first = mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8');
                $rest = mb_substr($word, 1, null, 'UTF-8');

                return $prefix . $first . $rest;
            },
            $collapsed,
        );

        return $result ?? $collapsed;
    }

    public function normaliseCourseCode(string $raw): string
    {
        $collapsed = preg_replace('/\s+/u', '', trim($raw));
        return mb_strtoupper($collapsed ?? trim($raw), 'UTF-8');
    }

    public function normaliseEnum(string $raw): string
    {
        return mb_strtolower(trim($raw), 'UTF-8');
    }

    public function normaliseNotes(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        return $trimmed === '' ? null : $trimmed;
    }
}
