<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use Generator;

final class CsvReader
{
    private const array REQUIRED_HEADERS = [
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

    /**
     * @return array{
     *  headers: list<string>,
     *  rows: Generator<int, array{line: int, raw: list<string>, mapped: array<string, string>}>
     * }
     */
    public function stream(string $filePath): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new ImportException(sprintf('CSV file is missing or unreadable: %s', $filePath));
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new ImportException(sprintf('Failed to open CSV file: %s', $filePath));
        }

        $rawHeaders = fgetcsv($handle, 0, ',', '"', '\\');
        if ($rawHeaders === false || $rawHeaders === [null]) {
            fclose($handle);
            throw new ImportException('CSV file is empty or missing a header row.');
        }

        $headers = $this->normaliseHeaders($rawHeaders);
        $this->validateHeaders($headers);

        $rows = (function () use ($handle, $headers): Generator {
            try {
                $line = 0;
                while (($record = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                    $line++;
                    $raw = array_map(
                        static fn (?string $cell): string => $cell ?? '',
                        $record,
                    );

                    $mapped = [];
                    foreach ($headers as $index => $header) {
                        $mapped[$header] = $raw[$index] ?? '';
                    }

                    yield [
                        'line' => $line,
                        'raw' => $raw,
                        'mapped' => $mapped,
                    ];
                }
            } finally {
                fclose($handle);
            }
        })();

        return [
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    /**
     * @param list<?string> $rawHeaders
     * @return list<string>
     */
    private function normaliseHeaders(array $rawHeaders): array
    {
        $headers = [];
        foreach ($rawHeaders as $index => $header) {
            $value = $header ?? '';
            if ($index === 0) {
                $value = preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;
            }
            $headers[] = strtolower(trim($value));
        }

        return $headers;
    }

    /**
     * @param list<string> $headers
     */
    private function validateHeaders(array $headers): void
    {
        $nonEmpty = array_filter($headers, static fn (string $h): bool => $h !== '');
        if (count($nonEmpty) !== count(array_unique($nonEmpty))) {
            throw new ImportException('CSV header row contains duplicate column names.');
        }

        $missing = array_values(array_diff(self::REQUIRED_HEADERS, $headers));
        if ($missing !== []) {
            throw new ImportException(
                sprintf('CSV header is missing required column(s): %s', implode(', ', $missing)),
            );
        }
    }
}
